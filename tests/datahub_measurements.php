<?php

declare(strict_types=1);

// Isolated XML fixtures and SQLite in memory. No kernel, environment files or network.
use App\Command\HarvestDatahubObjectsCommand;
use App\Controller\ReportController;
use App\Datahub\LidoMeasurements;
use App\Entity\{Actor, IIIFManifest, ObjectLogEntry, ObjectManifest, ObjectRecord, OrganizationContact, Project, ProjectObject, Report, ReportActor, ReportSeries};
use App\Service\{ObjectChangeLogger, ProjectReportDefaults, ReportMeasurementDefaults, ReportMeasurementSync};
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\{EntityManager, ORMSetup};
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\{Container, ParameterBag\ParameterBag};
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

$root = dirname(__DIR__);
require $root . '/vendor/composer/ClassLoader.php';
require $root . '/vendor/symfony/deprecation-contracts/function.php';
$loader = new Composer\Autoload\ClassLoader();
foreach (require $root . '/vendor/composer/autoload_psr4.php' as $prefix => $paths) {
    $loader->addPsr4($prefix, $paths);
}
$loader->register();

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function measure(string $type, string $value, string $unit): string
{
    return '<measurementsSet><measurementType>' . $type . '</measurementType><measurementValue>' . $value
        . '</measurementValue><measurementUnit>' . $unit . '</measurementUnit></measurementsSet>';
}

function group(string $extent, string $values, string $display = '', string $description = ''): string
{
    return '<objectMeasurementsSet><displayObjectMeasurements>' . $display . '</displayObjectMeasurements><objectMeasurements>'
        . $values . '<extentMeasurements>' . $extent . '</extentMeasurements><qualifierMeasurements>' . $description . '</qualifierMeasurements></objectMeasurements></objectMeasurementsSet>';
}

function record(string $groups): SimpleXMLElement
{
    return new SimpleXMLElement('<lido xmlns="http://www.lido-schema.org"><workID>TEST-1</workID><descriptiveMetadata xml:lang="nl"><objectIdentificationWrap><objectMeasurementsWrap>'
        . $groups . '</objectMeasurementsWrap></objectIdentificationWrap></descriptiveMetadata></lido>', LIBXML_NONET);
}

$parser = new LidoMeasurements();
// One outer set per axis. TMS numbers are already in cm even for a display in mm.
$fixture = record(
    group('Dagmaat', measure('Hoogte', '48', 'Centimeters'), '480 × 380 mm')
    . group('Dagmaat', measure('Breedte', '38', 'Centimeters'), '480 × 380 mm')
    . group('Volledig', measure('Hoogte', '227', 'mm'), '22,7 × 27,5 × 1,2 cm')
    . group('Volledig', measure('Breedte', '0.275', 'm'), '22,7 × 27,5 × 1,2 cm')
    . group('Volledig', measure('Diepte', '12', 'mm'), '22,7 × 27,5 × 1,2 cm')
    . group('Inclusief lijst', measure('Hoogte', '40', 'Centimeters') . measure('Breedte', '44.5', 'cm') . measure('Diepte', '0', 'cm') . measure('Gewicht', '7500', 'g'))
    . group('Onderdeel', measure('Hoogte', '440', 'cm'))
);
$measurements = $parser->extract($fixture, 'nl');
check($measurements[0]['values'] === ['height' => '48', 'width' => '38'], 'Do not apply the display conversion twice.');
check($measurements[1]['values'] === ['height' => '22.7', 'width' => '27.5', 'depth' => '1.2'], 'Merge matching axes and convert to cm.');
check($measurements[2]['values']['depth'] === '0' && $measurements[2]['values']['weight'] === '7.5', 'Keep raw zeroes and convert weights to kg.');
check($parser->extract($fixture, 'en') === [] && $parser->extract(record(''), 'nl') === [], 'Respect language and absent measurements.');
$values = static fn (string $xml): array => $parser->extract(record($xml), 'nl')[0]['values'] ?? [];
check($values('<objectMeasurementsSet><displayObjectMeasurements>10 × 20 cm</displayObjectMeasurements></objectMeasurementsSet>') === ['height' => '10', 'width' => '20'], 'Display-only record.');
check($values(group('Volledig', measure('', '100', 'mm') . measure('', '2,5', 'dm') . measure('', '1', 'in'))) === ['height' => '10', 'width' => '25', 'depth' => '2.54'], 'Unlabelled triples use H × W × D.');
check($values(group('Dagmaat', measure('', '48', 'Millimeters'), '480 × 380 mm') . group('Dagmaat', measure('', '38', 'Millimeters') . measure('Gewicht', '1', 'kg'), '480 × 380 mm')) === ['height' => '4.8', 'width' => '3.8', 'weight' => '1'], 'Structured fields win over conflicting display text.');
check($values(group('Volledig', measure('Breedte', '12', 'cm') . measure('Hoogte', '10', 'cm'))) === ['width' => '12', 'height' => '10'], 'Explicit axes override position.');
check($values(group('Volledig', '', '10 x 20 mm')) === ['height' => '1', 'width' => '2'], 'Display pair.');
check($values(group('Volledig', '', '1,2 × 2,3 × 0,5 m')) === ['height' => '120', 'width' => '230', 'depth' => '50'], 'Decimal commas.');
check($values(group('Volledig', measure('Hoogte', '0', 'cm'), '10 × 20 cm')) === ['height' => '0', 'width' => '20'], 'Explicit zero is retained in the source.');
check($values(group('Volledig', measure('Hoogte', '10', 'unknown'), '10 × 20 cm')) === ['width' => '20'], 'Unsupported units are not guessed.');
check($values(group('Volledig', measure('Diameter', '10', 'cm'), '10 × 20 cm')) === ['diameter' => '10'], 'Do not invent width for a diameter.');
foreach (['10 × 20', '10 cm', 'circa 10 × 20 cm', '10 × 20 cubits'] as $display) {
    check($parser->extract(record(group('Volledig', '', $display)), 'nl') === [], 'Do not guess missing units or interpret prose.');
}
$unlabelled = $parser->extract(record(group('Inclusief lijst', measure('Hoogte', '30', 'cm'), '30 × 40 cm')
    . group('Inclusief lijst', measure('Gewicht', '4', 'kg'), '30 × 60 cm')), 'nl');
check(count($unlabelled) === 2 && !isset($unlabelled[0]['values']['weight']), 'A second reading cannot silently supply the first weight.');
$ambiguous = $parser->extract(record(group('Volledig', measure('Hoogte', '10', 'cm'))
    . group('Volledig', measure('Hoogte', '20', 'cm') . measure('Breedte', '15', 'cm'))), 'nl');
check(array_column($ambiguous, 'values') === [['height' => '10'], ['width' => '15'], ['height' => '20']], 'Do not invent a pair when the public keys are identical and the heights conflict.');
$panels = $parser->extract(record(group('Onderdeel', '', '37 × 20,5 × 2 cm', 'Afmeting rechterluik inclusief lijst')
    . group('Onderdeel', '', '37 × 20,5 × 2 cm', 'Afmeting linkerluik inclusief lijst')), 'nl');
check(count($panels) === 2 && $panels[0]['values'] === $panels[1]['values'], '255-256-530-531 has distinct panels with identical dimensions.');

$object = (new ObjectRecord('TEST-1', 'Fixture'))->setObjectType(ObjectRecord::TYPE_PAINTING);
$object->applyDatahubSync('TEST-1', 'fixture', ['measurements' => $measurements]);
$defaults = new ReportMeasurementDefaults();
$data = $defaults->for($object);
$rows = $data['measurement_groups'][0]['rows'];
check(count($data['measurement_groups']) === 1 && $data['number_of_parts'] === '1', 'Single work has one group.');
check(array_column($rows, 'kind') === ['With frame', 'Without frame', 'reports.measured_component'], 'No duplicate total and no Dagmaat.');
check($rows[0]['source']['height'] === '40' && !isset($rows[0]['source']['depth']) && $rows[1]['source']['height'] === '22.7', 'Positive values are locked, missing depth stays editable.');
$object->setObjectType(ObjectRecord::TYPE_WORK_ON_PAPER);
$paper = $defaults->for($object)['measurement_groups'][0]['rows'];
check($paper[3]['kind'] === 'Box' && !$paper[3]['source'] && $paper[4]['kind'] === 'Passe-partout', 'Paper accessories remain editable.');

// Actual harvest prepare/sync and draft creation, with an isolated database.
$config = ORMSetup::createAttributeMetadataConfiguration([$root . '/src/Entity'], true, __DIR__, new ArrayAdapter());
$config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER));
$config->setAutoGenerateProxyClasses(Doctrine\ORM\Proxy\ProxyFactory::AUTOGENERATE_EVAL);
$manager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
(new SchemaTool($manager))->createSchema(array_map($manager->getClassMetadata(...), [
    ObjectRecord::class, ObjectLogEntry::class, ObjectManifest::class, IIIFManifest::class,
    Project::class, ProjectObject::class, ReportSeries::class, Report::class, ReportActor::class, Actor::class, OrganizationContact::class,
]));
$sync = new ReportMeasurementSync($manager, $defaults);
$harvest = new HarvestDatahubObjectsCommand($manager, new ParameterBag(), new ObjectChangeLogger($manager), $parser, new \App\Service\MainImageHistory($manager), $sync);
$fixture->registerXPathNamespace('lido', 'http://www.lido-schema.org');
$prepared = (new ReflectionMethod($harvest, 'prepareData'))->invoke($harvest, $fixture, 'fixture', [
    'namespace' => 'lido', 'language' => 'nl', 'data_definition' => ['id' => ['xpath' => 'workID']], 'placeholder_images' => [],
]);
check($prepared['source_data']['measurements'] === $measurements, 'The actual harvest must include the measurements.');
(new ReflectionMethod($harvest, 'preloadBatch'))->invoke($harvest, [$prepared]);
(new ReflectionMethod($harvest, 'syncPreparedRecord'))->invoke($harvest, $prepared);
$manager->flush();
$manager->clear();
$object = $manager->getRepository(ObjectRecord::class)->findOneBy(['inventoryNumber' => 'TEST-1']);
$object->setObjectType(ObjectRecord::TYPE_PAINTING);
check($object->getSourceData()['measurements'] === $measurements, 'Measurements survive persistence.');
check(isset($manager->getRepository(ObjectLogEntry::class)->findOneBy(['objectRecord' => $object])->getChanges()['datahub.measurements']), 'Imported dimensions are logged.');
$series = new ReportSeries($object);
$manager->persist($series);
$manager->flush();
$reflection = new ReflectionClass(ReportController::class);
$controller = $reflection->newInstanceWithoutConstructor();
foreach (['entityManager' => $manager, 'measurementSync' => $sync, 'projectReportDefaults' => new ProjectReportDefaults()] as $name => $service) {
    $reflection->getProperty($name)->setValue($controller, $service);
}
$container = new Container();
$container->set('security.token_storage', new TokenStorage());
$controller->setContainer($container);
$first = $reflection->getMethod('createDraft')->invoke($controller, $series);
check($first->getData() === $data, 'New standalone report receives imported dimensions.');
$changed = ReportMeasurementDefaults::submitted($object, $data, [
    'number_of_parts' => '1', 'recommendation' => 'Keep dry',
    'measurement_groups' => [['rows' => [['height' => '999', 'depth' => '2', 'description' => 'Handwritten']]]],
]);
check($changed['measurement_groups'][0]['rows'][0]['source']['height'] === '40', 'Server rejects overrides.');
$first->setData($changed)->finalize(null);
$manager->flush();
$before = $first->getData();
$next = $reflection->getMethod('createDraft')->invoke($controller, $series);
check($next->getData()['measurement_groups'][0]['rows'][0]['manual']['depth'] === '2' && $next->getData()['recommendation'] === 'Keep dry', 'Copy manual additions on follow-up.');
$manager->flush();
$firstId = $first->getId();
$nextId = $next->getId();
$measurements[2]['values']['height'] = '41';
$object->applyDatahubSync('TEST-1', 'fixture', ['measurements' => $measurements]);
$manager->flush();
$manager->clear();
check($sync->synchronizeDrafts([], ['other' => true]) === 0, 'A limited harvest leaves unrelated drafts alone.');
check($sync->synchronizeDrafts($sync->previousMeasurements()) === 1, 'Refresh only the active report.');
$next = $manager->find(Report::class, $nextId);
$row = $next->getData()['measurement_groups'][0]['rows'][0];
check($row['source']['height'] === '41' && $row['manual']['depth'] === '2' && $row['manual']['description'] === 'Handwritten', 'Updated source, retained additions.');
check($manager->find(Report::class, $firstId)->getData() === $before, 'Finalized snapshot unchanged.');
check($sync->synchronizeDrafts([]) === 0, 'Repeated harvest leaves the version unchanged.');

// Realistic KMSKA relations, multiple measurement states and independently updated child records.
$relation = static fn (string $term, string $number): string => '<relatedWorkSet><relatedWork><object>'
    . '<objectID lido:type="local" lido:source="TMS">' . $number . '</objectID><objectID lido:type="oai">ignore</objectID>'
    . '</object></relatedWork><relatedWorkRelType><term>' . $term . '</term></relatedWorkRelType></relatedWorkSet>';
$relations = $relation('geheel', '168') . $relation('geheel', '169') . $relation('geheel', '170')
    . $relation('geheel', '169') . $relation('deel van', 'other') . $relation('kopie', 'other');
$xml = record(group('Inclusief lijst', measure('Hoogte', '193', 'Centimeters'), '193 × 494 × 12,6 cm', 'open toestand')
    . group('Inclusief lijst', measure('Hoogte', '193', 'Centimeters') . measure('Diepte', '0', 'Centimeters'), '193 × 248,8 cm', 'gesloten toestand'));
$xml = new SimpleXMLElement(str_replace(['<lido xmlns=', '</descriptiveMetadata>'], [
    '<lido xmlns:lido="http://www.lido-schema.org" xmlns=',
    '<objectRelationWrap><relatedWorksWrap>' . $relations . '</relatedWorksWrap></objectRelationWrap></descriptiveMetadata>',
], $xml->asXML()), LIBXML_NONET);
check($parser->parts($xml, 'nl') === ['168', '169', '170'] && !$parser->parts($xml, 'en'), 'Only direct, distinct local TMS parts.');
$parent = new ObjectRecord('168-170', 'Triptych');
$source = ['object_type_nl' => 'drieluik', 'measurements' => $parser->extract($xml, 'nl'), 'measurement_parts' => $parser->parts($xml, 'nl')];
$parent->applyDatahubSync('168-170', 'parent', $source);
$manager->persist($parent);
foreach (['168' => 'middenluik', '169' => 'linkerluik,binnen'] as $number => $name) {
    $number = (string) $number;
    $part = new ObjectRecord($number, 'Test');
    $part->applyDatahubSync($number, $number, ['object_type_nl' => 'drieluik[' . $name . ']',
        'measurements' => ['Inclusief lijst' => ['height' => '182.7'], 'Dagmaat' => ['width' => '98.7']]]);
    $manager->persist($part);
}
$manager->flush();
$multi = $sync->data($parent, []);
$groups = $multi['measurement_groups'];
check($multi['number_of_parts'] === '3' && count($groups) === 4, 'Total plus three parts, including a missing record.');
check($groups[2]['name'] === 'linkerluik, binnen' && $groups[3]['inventory'] === '170', 'Part names and numbers.');
check($groups[2]['rows'][0]['source']['height'] === '182.7' && !$groups[2]['rows'][1]['source'], 'Child dimensions, never substitute sight size.');
check($groups[0]['rows'][0]['source']['width'] === '494' && $groups[0]['rows'][1]['source']['width'] === '248.8', 'Both whole-work states.');
$multi = ReportMeasurementDefaults::submitted($parent, $multi, ['number_of_parts' => '1', 'measurement_groups' => [
    0 => ['rows' => [1 => ['width' => '0', 'depth' => '3', 'description' => 'spoof']]],
    2 => ['inventory' => 'spoof', 'rows' => [1 => ['width' => '98']]],
    90 => ['rows' => [['height' => '123']]],
]]);
check($multi['number_of_parts'] === '3' && count($multi['measurement_groups']) === 4 && $multi['measurement_groups'][0]['rows'][1]['manual'] === ['depth' => '3'], 'Do not trust posted labels, axes, count or extra groups.');
$source['measurement_parts'] = ['169', '168', '170'];
$source['measurements'] = array_reverse($source['measurements']);
$source['measurements'][0]['values']['width'] = '249';
$parent->applyDatahubSync('168-170', 'parent', $source);
$multi = $sync->data($parent, $multi);
check($multi['measurement_groups'][0]['rows'][0]['manual']['depth'] === '3' && $multi['measurement_groups'][1]['rows'][1]['manual']['width'] === '98', 'Follow qualified state and inventory across changes in order.');
$source['measurements'][0]['values']['depth'] = '4';
$parent->applyDatahubSync('168-170', 'parent', $source);
$multi = $sync->data($parent, $multi);
$readings = $multi['measurement_groups'][0]['rows'];
check($readings[0]['source']['depth'] === '4' && end($readings)['manual']['depth'] === '3' && isset(end($readings)['review']), 'Do not silently discard a conflicting manual measurement.');
check($sync->data($parent, $multi) === $multi, 'Conflicts remain stable on subsequent harvests.');

// A harvest of a child by itself must still update its parent draft.
$series = new ReportSeries($parent);
$parentDraft = (new Report($series))->setData($multi);
$manager->persist($series);
$manager->persist($parentDraft);
$manager->flush();
$parentDraftId = $parentDraft->getId();
$version = $parentDraft->getVersion();
$part = $manager->getRepository(ObjectRecord::class)->findOneBy(['inventoryNumber' => '169']);
$partSource = $part->getSourceData();
$partSource['measurements']['Inclusief lijst']['height'] = '183';
$part->setSourceData($partSource);
$manager->flush();
$manager->clear();
check($sync->synchronizeDrafts([], ['169' => true]) === 1, 'Refresh a parent when only its child was harvested.');
$parentDraft = $manager->find(Report::class, $parentDraftId);
$group = $parentDraft->getData()['measurement_groups'][1];
check($group['rows'][0]['source']['height'] === '183' && $group['rows'][1]['manual']['width'] === '98', 'Keep additions on the correct child.');
check($parentDraft->getVersion() > $version, 'A stale browser must not overwrite the refresh.');
$reflection->getMethod('applySubmittedReport')->invoke($controller, $parentDraft, new \Symfony\Component\HttpFoundation\Request([], [
    'report_data' => ['measurement_groups' => [1 => ['rows' => [['height' => '999', 'source' => ['height' => '999']]]]]],
]));
check($parentDraft->getData()['measurement_groups'][1]['rows'][0]['source']['height'] === '183', 'The actual save and preview path enforces source protection.');
$manager->clear();

// Match legacy imports against their pre-harvest snapshot, including the old mm/cm error.
$legacy = new ObjectRecord('OLD', 'Old draft');
$legacy->applyDatahubSync('OLD', 'old', ['measurements' => ['Inclusief lijst' => ['height' => '4.72', 'width' => '3.74', 'depth' => '0']]]);
$legacy->setObjectType(ObjectRecord::TYPE_PAINTING);
$series = new ReportSeries($legacy);
$draft = (new Report($series))->setData(['number_of_parts' => '1', 'height_full' => '4.72', 'width_full' => '3.74',
    'measurement_parts' => [1 => ['height_with_frame' => '4.72', 'width_with_frame' => '3.74', 'depth_with_frame' => '0', 'weight_with_frame' => '8']],
    'unrelated' => 'preserve']);
foreach ([$legacy, $series, $draft] as $entity) $manager->persist($entity);
$manager->flush();
$id = $draft->getId();
$previous = $sync->previousMeasurements();
$legacy->applyDatahubSync('OLD', 'old', ['measurements' => $parser->extract(record(group('Inclusief lijst', measure('Hoogte', '47.2', 'Centimeters'), '472 × 374 × 13 mm')), 'nl')]);
$manager->flush();
$manager->clear();
$sync->synchronizeDrafts($previous);
$migrated = $manager->find(Report::class, $id)->getData();
$readings = $migrated['measurement_groups'][0]['rows'];
check(count($readings) === 2 && $readings[0]['source']['height'] === '47.2' && $readings[0]['manual'] === ['weight' => '8'], 'Correct old source values once, keep manually entered weight.');
check(!isset($migrated['height_full']) && !isset($migrated['measurement_parts']) && $migrated['unrelated'] === 'preserve', 'Retire duplicate flat fields without changing other sections.');

$plain = (new ObjectRecord('MANUAL', 'Painting'))->setObjectType(ObjectRecord::TYPE_PAINTING);
$single = $defaults->for($plain, ['number_of_parts' => '1', 'height_full' => '10',
    'measurement_parts' => [1 => ['height_with_frame' => '10', 'weight_with_frame' => '3', 'width_without_frame' => '5']]]);
$readings = $single['measurement_groups'][0]['rows'];
check(count($readings) === 2 && $readings[0]['manual'] === ['height' => '10', 'weight' => '3'] && $readings[1]['manual']['width'] === '5', 'Combine complementary manual entries for a single work.');
$manual = ReportMeasurementDefaults::submitted($plain, $single, ['number_of_parts' => '2', 'measurement_groups' => [
    1 => ['name' => 'Left', 'rows' => [['width' => '14']]],
    2 => ['name' => 'Right', 'rows' => [['width' => '15']]],
]]);
check($defaults->for($plain, $manual) === $manual, 'Manual part names, measurements and count survive refresh.');

echo "PASS: LIDO sets, units, harvest, source protection, draft refresh, manual additions and finalized snapshots.\n";
