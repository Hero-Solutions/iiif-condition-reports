<?php
declare(strict_types=1);

// Both linking routes, using an in-memory database and local request fixtures.
use App\Controller\ReportSeriesController;
use App\Entity\{Actor, ObjectRecord, OrganizationContact, Project, ProjectActor, ProjectObject, ProjectObjectActor, Report, ReportActor, ReportSeries};
use App\Service\TmsReportSync;
use App\Value\ActorRole;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\{EntityManager, ORMSetup};
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\{Request, RequestStack, Session\Session, Session\Storage\MockArraySessionStorage};
use Symfony\Component\Routing\{Generator\UrlGenerator, RequestContext, Route, RouteCollection};
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};

$root = dirname(__DIR__);
require $root . '/vendor/composer/ClassLoader.php';
require $root . '/vendor/symfony/deprecation-contracts/function.php';
$loader = new Composer\Autoload\ClassLoader();
foreach (require $root . '/vendor/composer/autoload_psr4.php' as $prefix => $paths) $loader->addPsr4($prefix, $paths);
$loader->register();

function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$config = ORMSetup::createAttributeMetadataConfiguration([$root . '/src/Entity'], true, __DIR__, new ArrayAdapter());
$config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER));
$config->setAutoGenerateProxyClasses(Doctrine\ORM\Proxy\ProxyFactory::AUTOGENERATE_EVAL);
$em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
(new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
$em->getConnection()->executeStatement('PRAGMA foreign_keys = ON');
$sync = new TmsReportSync($em, '8369', 'KMSKA');
$controller = new ReportSeriesController($em, $sync);
$routes = new RouteCollection();
$routes->add('reports_edit', new Route('/{_locale}/reports/{id}/edit'));
$routes->add('projects_edit', new Route('/{_locale}/projects/{id}/edit'));
$routes->add('reports_show', new Route('/{_locale}/reports/{id}'));
$stack = new RequestStack();
$container = new Container();
$container->set('router', new UrlGenerator($routes, new RequestContext()));
$container->set('request_stack', $stack);
$container->set('security.csrf.token_manager', new class implements CsrfTokenManagerInterface {
    public function getToken(string $tokenId): CsrfToken { return new CsrfToken($tokenId, 'fixture'); }
    public function refreshToken(string $tokenId): CsrfToken { return $this->getToken($tokenId); }
    public function removeToken(string $tokenId): ?string { return null; }
    public function isTokenValid(CsrfToken $token): bool { return $token->getValue() === 'fixture'; }
});
$controller->setContainer($container);
$post = static function (array $fields) use ($stack): Request {
    $request = Request::create('/fixture', 'POST', $fields + ['_token' => 'fixture']);
    $request->setLocale('nl');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $stack->pop();
    $stack->push($request);
    return $request;
};

$object = new ObjectRecord('001', 'Work');
$standalone = new ReportSeries($object);
$local = new Project('Local project', Project::TYPE_OTHER);
$localLink = new ProjectObject($local, $object);
$museum = new Actor('Museum', Actor::TYPE_ORGANIZATION);
$contact = new OrganizationContact($museum, 'Contact');
$courier = new Actor('Courier');
$draft = (new Report($standalone, Report::TYPE_RESEARCH))->setDescription('My notes')->setData(['condition' => 'Intact']);
$existing = (new ReportActor($draft, $museum))->setRole(ActorRole::OWNER_LENDER);
$projectActor = (new ProjectActor($local, $museum))->setRole(ActorRole::OWNER_LENDER);
$objectActor = (new ProjectObjectActor($localLink, $courier))->setRole(ActorRole::OTHER)->setCustomRole('Transport');
$withContact = (new ProjectObjectActor($localLink, $museum))->setRole(ActorRole::OWNER_LENDER)->setContactPerson($contact);
foreach ([$object, $standalone, $local, $localLink, $museum, $contact, $courier, $draft, $existing, $projectActor, $objectActor, $withContact] as $entity) {
    $em->persist($entity);
}
$em->flush();
$actors = $em->getRepository(ReportActor::class);
$controller->linkProject($draft, $post(['project_id' => $local->getId()]));
check($draft->getProject() === $local && $draft->getType() === Report::TYPE_RESEARCH && $draft->getDescription() === 'My notes'
    && $draft->getData() === ['condition' => 'Intact'], 'Linking from the report changed its contents.');
check($actors->count(['report' => $draft]) === 3 && $actors->find($existing->getId()) === $existing, 'Existing actor lost or duplicated.');
check($actors->count(['report' => $draft, 'contactPerson' => $contact]) === 1, 'Distinct contact person lost.');
check($actors->findOneBy(['report' => $draft, 'actor' => $courier])?->getCustomRole() === 'Transport', 'Object actor or custom role lost.');

// Older data may contain several standalone drafts. Only the selected ones should be linked.
$start = new DateTimeImmutable('2027-02-01');
$end = new DateTimeImmutable('2027-03-01');
$loan = (new Project('Loan', Project::TYPE_LOAN))->setStartDate($start)->setEndDate($end)->setDescription('Project notes');
$loan->applyTmsSource('loans', '1', ['record' => ['LoanIn' => '1', 'Remarks' => 'Project notes']], $start);
$link = (new ProjectObject($loan, $object))->setNotes('Object notes');
$lender = (new ProjectActor($loan, $museum))->setRole(ActorRole::OWNER_LENDER);
$lender->applyTmsSource('10', $museum, ['record' => []]);
$duplicate = (new ProjectObjectActor($link, $museum))->setRole(ActorRole::OWNER_LENDER);
$duplicate->applyTmsSource('11', $museum, ['record' => []]);
$other = new Actor('Existing report actor');
$other->applyTmsSource(hash('sha256', 'fixture'), ['record' => ['ConstituentID' => '42']]);
$today = new DateTimeImmutable('today');
$filled = (new Report($standalone))->setStartedAt($today)->setReceiptAt($today)->setDescription('My description')->setReason('other')->setCustomReason('Inspection');
$keep = (new ReportActor($filled, $other))->setRole(ActorRole::CONSERVATOR);
$empty = (new Report($standalone))->setEndedAt($today);
$skipped = new Report($standalone);
$final = new Report($standalone);
$final->finalize(null);
foreach ([$loan, $link, $lender, $duplicate, $other, $filled, $keep, $empty, $skipped, $final] as $entity) $em->persist($entity);
$em->flush();
$controller->linkUnlinkedReports($loan->getId(), $object->getId(), $post([
    'report_ids' => [$filled->getId(), $empty->getId(), $final->getId(), $draft->getId()],
]));
$em->clear();
$reports = $em->getRepository(Report::class);
$filled = $reports->find($filled->getId());
$empty = $reports->find($empty->getId());
check($filled->getProject()?->getId() === $loan->getId() && $empty->getSeries() === $filled->getSeries(), 'Selected reports not linked.');
check($filled->getStartedAt() == $today && $filled->getEndedAt() == $end && $filled->getReceiptAt() == $today
    && $filled->getDescription() === 'My description' && $filled->getCustomReason() === 'Inspection', 'Existing basis fields were overwritten or missing dates not filled.');
check($empty->getStartedAt() == $start && $empty->getEndedAt() == $today && $empty->getReceiptAt() === null, 'Incorrect dates after linking.');
check($empty->getDescription() === null, 'Linking must leave the report description empty.');
check($actors->find($keep->getId())?->getRole() === ActorRole::CONSERVATOR, 'Linking incorrectly cleaned up an existing actor.');
check($actors->count(['report' => $filled]) === 3 && $actors->count(['report' => $empty]) === 2, 'Project, object or institution duplicated or missing.');
foreach ([$filled, $empty] as $report) {
    check($actors->findOneBy(['report' => $report, 'role' => ActorRole::BORROWER])?->getActor()->getName() === 'KMSKA', 'Missing institution.');
}
check($reports->find($skipped->getId())->getProject() === null && $reports->find($final->getId())->getProject() === null
    && $reports->find($draft->getId())->getProject()?->getId() === $local->getId(), 'Unselected, finalized or already linked report changed.');

// If the second link fails, the first report must not be left partly linked.
$extra = new Report($em->find(ReportSeries::class, $standalone->getId()));
$em->persist($extra);
$em->flush();
$db = $em->getConnection();
$db->executeStatement("CREATE TRIGGER fail_second_link BEFORE UPDATE ON reports WHEN OLD.id = " . $extra->getId()
    . " BEGIN SELECT RAISE(ABORT, 'fixture link failure'); END");
try {
    $controller->linkUnlinkedReports($loan->getId(), $object->getId(), $post(['report_ids' => [$skipped->getId(), $extra->getId()]]));
    throw new RuntimeException('Expected the second link to fail.');
} catch (Doctrine\DBAL\Exception $error) {
    check(str_contains($error->getMessage(), 'fixture link failure'), 'Unexpected database failure.');
}
check($db->fetchOne('SELECT project_id FROM reports WHERE id = ?', [$skipped->getId()]) === null
    && (int) $db->fetchOne('SELECT COUNT(*) FROM report_actors WHERE report_id = ?', [$skipped->getId()]) === 0, 'Partial batch survived rollback.');
echo "PASS: linking from both screens, preserving fields and actors, project defaults and duplicate prevention.\n";
