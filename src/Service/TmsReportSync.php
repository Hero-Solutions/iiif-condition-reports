<?php
declare(strict_types=1);

namespace App\Service;

use App\Entity\{Actor, ProjectActor, ProjectObject, ProjectObjectActor, Report, ReportActor, ReportSeries};
use App\Value\ActorRole;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/** Applies project data to reports and synchronizes existing TMS drafts. */
final class TmsReportSync
{
    public const ROLES = [ActorRole::OWNER_LENDER, ActorRole::BORROWER, ActorRole::COURIER, ActorRole::INSURER];
    private const CREATE = 'create';
    private const LINK = 'link';
    private const SYNC = 'sync';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly string $institutionConstituentId,
        private readonly string $institutionName,
    ) {}

    /** Runs inside the caller's transaction; finalized and archived reports are never changed. */
    public function synchronizeDrafts(): int
    {
        $em = $this->entityManager;
        $lastId = $updated = 0;
        do {
            $ids = $em->createQuery('SELECT r.id FROM App\Entity\Report r JOIN r.project p WHERE r.status = :status AND p.tmsId IS NOT NULL AND p.tmsPresent = true AND r.id > :last ORDER BY r.id')
                ->setParameter('status', Report::STATUS_ACTIVE)->setParameter('last', $lastId)->setMaxResults(100)->getSingleColumnResult();
            foreach ($ids as $id) {
                $lastId = (int) $id;
                $report = $em->find(Report::class, $id);
                $em->refresh($report, LockMode::PESSIMISTIC_WRITE);
                if ($this->apply($report)) ++$updated;
                $em->flush();
                $em->clear();
            }
        } while (count($ids) === 100);
        return $updated;
    }

    /** A new report takes the loan dates. A scheduled sync only fills missing dates. */
    public function apply(Report $report, bool $new = false): bool
    {
        return $this->applyProject($report, $new ? self::CREATE : self::SYNC);
    }

    /** Linking may add missing data, but must preserve the draft's own fields and actors. */
    public function link(Report $report, ReportSeries $series): void
    {
        $report->setSeries($series);
        $this->applyProject($report, self::LINK);
    }

    private function applyProject(Report $report, string $mode): bool
    {
        $project = $report->getProject();
        if (!$report->isEditable() || $project === null) return false;
        if ($mode === self::SYNC && $project->getTmsId() === null) return false;

        $link = $this->entityManager->getRepository(ProjectObject::class)->findOneBy([
            'project' => $project, 'objectRecord' => $report->getObjectRecord(),
        ]);
        $datesChanged = $project->getTmsType() === 'loans' && $this->applyLoanDates($report, $mode === self::CREATE);
        $actorsChanged = $this->applyActors($report, $link, $mode);
        return $datesChanged || $actorsChanged;
    }

    private function applyLoanDates(Report $report, bool $new): bool
    {
        $project = $report->getProject();
        $changed = false;
        $start = $project->getStartDate();
        if ($start !== null && ($new || $report->getStartedAt() === null) && $report->getStartedAt() != $start) {
            $report->setStartedAt($start);
            $changed = true;
        }
        $end = $project->getEndDate();
        if ($end !== null && ($new || $report->getEndedAt() === null) && $report->getEndedAt() != $end) {
            $report->setEndedAt($end);
            $changed = true;
        }

        return $changed;
    }

    private function applyActors(Report $report, ?ProjectObject $link, string $mode): bool
    {
        $em = $this->entityManager;
        $project = $report->getProject();
        $changed = false;
        $ownRole = $project->getTmsType() === 'loans' ? match ($project->getTmsData()['record']['LoanIn'] ?? null) {
            '1' => ActorRole::BORROWER,
            '0' => ActorRole::OWNER_LENDER,
            default => null,
        } : null;
        $seen = [];
        $hasInstitution = false;
        $existing = $report->getId() === null ? [] : $em->getRepository(ReportActor::class)->findBy(['report' => $report], ['id' => 'ASC']);
        foreach ($existing as $assignment) {
            $actor = $assignment->getActor();
            $imported = $actor->getTmsKey() !== null;
            $institution = $ownRole !== null && $this->isInstitution($actor)
                && in_array($assignment->getRole(), [ActorRole::OWNER_LENDER, ActorRole::BORROWER], true);
            if ($mode !== self::LINK && $imported && !in_array($assignment->getRole(), self::ROLES, true)) {
                $em->remove($assignment);
                $changed = true;
                continue;
            }
            if ($mode !== self::LINK && $institution && $assignment->getRole() !== $ownRole) {
                $assignment->setRole($ownRole);
                $changed = true;
            }
            $key = self::assignmentKey($assignment);
            if ($mode !== self::LINK && $imported && (isset($seen[$key]) || ($hasInstitution && $institution))) {
                $em->remove($assignment);
                $changed = true;
                continue;
            }
            $seen[$key] = true;
            if ($institution) $hasInstitution = true;
        }

        $order = ['createdAt' => 'ASC', 'id' => 'ASC'];
        $sources = $em->getRepository(ProjectActor::class)->findBy(['project' => $project], $order);
        if ($link !== null) $sources = array_merge($sources, $em->getRepository(ProjectObjectActor::class)->findBy(['projectObject' => $link], $order));
        foreach ($sources as $source) {
            if ($source->getTmsId() !== null) {
                if (!$source->isTmsPresent() || !in_array($source->getRole(), self::ROLES, true)) continue;
            } elseif ($mode === self::SYNC) {
                continue;
            }
            $role = $source->getRole();
            if ($ownRole !== null && $this->isInstitution($source->getActor())
                && in_array($role, [ActorRole::OWNER_LENDER, ActorRole::BORROWER], true)) $role = $ownRole;
            if ($hasInstitution && $this->isInstitution($source->getActor()) && $role === $ownRole) continue;
            $assignment = (new ReportActor($report, $source->getActor()))
                ->setRole($role)->setCustomRole($source->getCustomRole())->normalizeCustomRole()
                ->setContactPerson($source->getContactPerson());
            $key = self::assignmentKey($assignment);
            if (isset($seen[$key])) continue;
            $em->persist($assignment);
            $seen[$key] = true;
            $changed = true;
            if ($ownRole !== null && $this->isInstitution($source->getActor()) && $role === $ownRole) $hasInstitution = true;
        }
        if ($ownRole !== null && !$hasInstitution) {
            $em->persist((new ReportActor($report, $this->institution()))->setRole($ownRole));
            $changed = true;
        }
        return $changed;
    }

    /** Collapse duplicate imported assignments, preserving different names and addresses. */
    public static function assignmentKey(ReportActor|ProjectActor|ProjectObjectActor $assignment): string
    {
        $actor = $assignment->getActor();
        $identity = ['local', $actor->getId()];
        if ($actor->getTmsKey() !== null) {
            $record = $actor->getTmsData()['record'] ?? [];
            $identity = ['tms', ltrim((string) ($record['ConstituentID'] ?? ''), '0') ?: $actor->getTmsKey()];
            foreach (['Name', 'Alias', 'Type', 'Address', 'Postal', 'City', 'StateProvince', 'Country', 'Email', 'Phone', 'Mobile', 'Website'] as $field) {
                $identity[] = trim((string) $actor->{'get' . $field}());
            }
        }
        return hash('sha256', json_encode([$identity, $assignment->getRole(), $assignment->getCustomRole(), $assignment->getContactPerson()?->getId()], JSON_THROW_ON_ERROR));
    }

    /** Filter imported roles and duplicate assignments for the project screen, without deleting source history. */
    public static function projectAssignments(array $assignments): array
    {
        $result = $seen = [];
        foreach ($assignments as $assignment) {
            $imported = $assignment->getTmsId() !== null;
            if ($imported && (!$assignment->isTmsPresent() || !in_array($assignment->getRole(), self::ROLES, true))) continue;
            $key = self::assignmentKey($assignment);
            if ($imported && isset($seen[$key])) continue;
            $seen[$key] = true;
            $result[] = $assignment;
        }
        return $result;
    }

    private function isInstitution(Actor $actor): bool
    {
        return $actor->getTmsKey() !== null
            && ltrim((string) ($actor->getTmsData()['record']['ConstituentID'] ?? ''), '0') === $this->institutionConstituentId;
    }

    private function institution(): Actor
    {
        // A configured institution default has its own key; it never impersonates a ConXrefDetail row.
        $key = hash('sha256', 'tms-institution:' . $this->institutionConstituentId);
        $actor = $this->entityManager->getRepository(Actor::class)->findOneBy(['tmsKey' => $key]);
        if ($actor === null) {
            $actor = new Actor($this->institutionName, Actor::TYPE_ORGANIZATION);
            $actor->applyTmsSource($key, ['institution_default' => true, 'record' => [
                'ConstituentID' => $this->institutionConstituentId, 'DisplayName' => $this->institutionName, 'UnMasked' => '1',
            ]]);
            $this->entityManager->persist($actor);
        }
        return $actor;
    }
}
