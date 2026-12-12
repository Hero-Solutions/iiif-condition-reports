<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ObjectRecord;
use App\Entity\Report;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final class ReportMeasurementSync
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ReportMeasurementDefaults $defaults,
    ) {}

    /** Before the first new harvest, remember which legacy values came from the old import. */
    public function previousMeasurements(): array
    {
        $previous = [];
        $query = $this->em->createQuery('SELECT o.id, o.sourceData FROM App\Entity\Report r JOIN r.objectRecord o WHERE r.status = :status')
            ->setParameter('status', Report::STATUS_ACTIVE);
        foreach ($query->toIterable() as $row) {
            $measurements = $row['sourceData']['measurements'] ?? [];
            if (!array_is_list($measurements)) {
                $previous[$row['id']] = $measurements;
            }
        }

        return $previous;
    }

    /** Both standalone and project drafts need the complete harvest, including later child records. */
    public function synchronizeDrafts(array $previous, ?array $selected = null): int
    {
        $ids = $this->em->createQuery('SELECT r.id FROM App\Entity\Report r WHERE r.status = :status ORDER BY r.id')
            ->setParameter('status', Report::STATUS_ACTIVE)->getSingleColumnResult();
        $updated = 0;
        foreach (array_chunk($ids, 50) as $batch) {
            $this->em->wrapInTransaction(function () use ($batch, $previous, $selected, &$updated): void {
                $reports = $this->em->createQuery('SELECT r, o FROM App\Entity\Report r JOIN r.objectRecord o WHERE r.id IN (:ids) AND r.status = :status ORDER BY r.id')
                    ->setParameter('ids', $batch)->setParameter('status', Report::STATUS_ACTIVE)
                    ->setLockMode(LockMode::PESSIMISTIC_WRITE)->getResult();
                $pending = $numbers = [];
                foreach ($reports as $report) {
                    $object = $report->getObjectRecord();
                    $parts = $this->partNumbers($object);
                    if ($selected !== null && !isset($selected[$object->getInventoryNumber()]) && !array_intersect_key($parts, $selected)) {
                        continue;
                    }
                    $pending[] = [$report, $parts];
                    $numbers += $parts;
                }
                $records = $this->records($numbers);
                foreach ($pending as [$report, $parts]) {
                    $object = $report->getObjectRecord();
                    // array_intersect_key alone would impose another work's part order.
                    $children = array_replace($parts, array_intersect_key($records, $parts));
                    $data = $this->defaults->for($object, $report->getData(), $children, $previous[$object->getId()] ?? []);
                    if ($data !== $report->getData()) {
                        $report->setData($data);
                        ++$updated;
                    }
                }
            });
            $this->em->clear();
        }

        return $updated;
    }

    public function data(ObjectRecord $object, array $data): array
    {
        $current = $object->getSourceData()['measurements'] ?? [];
        return $this->defaults->for($object, $data, $this->records($this->partNumbers($object)), array_is_list($current) ? [] : $current);
    }

    private function partNumbers(ObjectRecord $object): array
    {
        $parts = array_fill_keys($object->getSourceData()['measurement_parts'] ?? [], null);
        unset($parts[$object->getInventoryNumber()]);
        return $parts;
    }

    /** Preserve catalogue order and keep a placeholder for each unavailable object. */
    private function records(array $parts): array
    {
        foreach (array_chunk(array_map('strval', array_keys($parts)), 500) as $numbers) {
            foreach ($this->em->getRepository(ObjectRecord::class)->findBy(['inventoryNumber' => $numbers]) as $part) {
                if (array_key_exists($part->getInventoryNumber(), $parts)) {
                    $parts[$part->getInventoryNumber()] = $part;
                }
            }
        }

        return $parts;
    }
}
