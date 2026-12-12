<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ObjectRecord;

final class ReportMeasurementDefaults
{
    public const AXES = ['height', 'width', 'depth', 'diameter', 'weight'];

    /**
     * Group zero is the work itself. Other groups are distinct catalogue records
     * or manually entered parts. Keep the source snapshot separate from user input.
     *
     * @param array<string, ObjectRecord|null> $parts keyed by inventory number
     */
    public function for(ObjectRecord $object, array $data = [], array $parts = [], array $previous = []): array
    {
        $legacy = !isset($data['measurement_groups']);
        if ($legacy) {
            $data = LegacyReportMeasurements::convert($object, $data, $previous);
        }
        $old = $data['measurement_groups'];
        $framed = self::framed($object);
        $whole = self::group($object, $framed, true);
        $whole['rows'] = $this->merge($whole['rows'], $old[0]['rows'] ?? []);
        unset($old[0]);
        $groups = [$whole];

        foreach ($parts as $number => $part) {
            $group = self::group($part, $framed, false, $object->getObjectType());
            $group['inventory'] = (string) $number;
            $group['name'] = $part ? $this->partName($part) : '';
            foreach ($old as $key => $prior) {
                if ($prior['inventory'] === (string) $number) {
                    $group['rows'] = $this->merge($group['rows'], $prior['rows']);
                    unset($old[$key]);
                    break;
                }
            }
            $groups[] = $group;
        }

        foreach ($old as $prior) {
            if ($prior['inventory'] !== '') {
                // A removed link must not move handwritten details to a different object.
                foreach ($this->merge([], $prior['rows']) as $row) {
                    $row['review'] = trim($prior['inventory'] . ' ' . $prior['name'] . ' ' . $row['review']);
                    $groups[0]['rows'][] = $row;
                }
                continue;
            }
            if ($legacy && $parts && $prior['name'] === '' && !array_filter(array_column($prior['rows'], 'manual'))) {
                continue;
            }
            $groups[] = $prior;
        }

        $count = count($groups) - 1;
        if ($count > 0 || !empty($data['number_of_parts']) || !empty($object->getSourceData()['measurements'])) {
            $data['number_of_parts'] = (string) max(1, $count);
        }
        $data['measurement_groups'] = $groups;

        return $data;
    }

    private static function framed(ObjectRecord $object): bool
    {
        if (in_array($object->getObjectType(), [ObjectRecord::TYPE_PAINTING, ObjectRecord::TYPE_WORK_ON_PAPER], true)) {
            return true;
        }
        $source = $object->getSourceData();
        if (preg_match('/luik|ptiek/iu', $source['object_type_nl'] ?? '')) {
            return true;
        }
        foreach ($source['measurements'] ?? [] as $key => $row) {
            if (mb_strtolower((string) ($row['extent'] ?? $key)) === 'inclusief lijst') {
                return true;
            }
        }
        return false;
    }

    private function partName(ObjectRecord $part): string
    {
        $type = $part->getSourceData()['object_type_nl'] ?? '';
        if (preg_match('/\[([^\]]+)\]/u', $type, $match)) {
            return preg_replace('/,\s*/u', ', ', $match[1]);
        }
        $name = trim((string) ($part->getTmsData()['record']['ObjectName'] ?? ''));
        $title = $part->getTitle();

        return $name ?: ($title === $part->getInventoryNumber() ? '' : $title);
    }

    public static function blankPart(ObjectRecord $object): array
    {
        return self::group(null, self::framed($object), false, $object->getObjectType());
    }

    private static function group(?ObjectRecord $object, bool $framed, bool $whole, ?string $type = null): array
    {
        $type ??= $object?->getObjectType();
        $framed = $framed || ($object && self::framed($object));
        $paper = $type === ObjectRecord::TYPE_WORK_ON_PAPER;
        $basic = $framed ? ['With frame', 'Without frame'] : ['Measurements'];
        $byKind = array_fill_keys($basic, []);
        foreach ($object?->getSourceData()['measurements'] ?? [] as $key => $measurement) {
            // Older harvests stored a single set of axes under each extent.
            $kind = match (mb_strtolower((string) ($measurement['extent'] ?? $key))) {
                'inclusief lijst' => 'With frame',
                'volledig' => $framed ? 'Without frame' : 'Measurements',
                '' => 'Measurements',
                'onderdeel' => 'reports.measured_component',
                'inclusief sokkel' => 'reports.with_base',
                'sokkel' => 'reports.base_measurements',
                'grondvlak' => 'reports.footprint',
                'passe-partout' => 'Passe-partout',
                'opzetvel' => 'reports.mount_sheet',
                'moetlijn' => 'reports.plate_mark',
                'overige' => 'reports.other_measurements',
                default => null,
            };
            if ($kind === null) {
                continue;
            }
            $source = [];
            foreach (self::AXES as $axis) {
                $value = ($measurement['values'] ?? $measurement)[$axis] ?? null;
                if (is_numeric($value) && (float) $value > 0) {
                    $source[$axis] = (string) $value;
                }
            }
            if ($source === []) {
                continue;
            }
            if (($measurement['description'] ?? '') !== '') {
                $source['description'] = $measurement['description'];
            }
            $byKind[$kind][] = self::row($kind, $source);
        }

        if ($paper) {
            if ($whole) {
                $byKind['Box'] = [];
            }
            $byKind['Passe-partout'] ??= [];
            $byKind['Window in the passe-partout'] = [];
        }
        $rows = [];
        foreach ($byKind as $kind => $readings) {
            array_push($rows, ...($readings ?: [self::row($kind)]));
        }

        return ['inventory' => '', 'name' => '', 'rows' => $rows];
    }

    public static function row(string $kind, array $source = [], array $manual = []): array
    {
        return compact('kind', 'source', 'manual');
    }

    /**
     * Match all exact readings before considering a changed measurement. Order
     * alone is unreliable. Keep ambiguous or conflicting input as a separate row.
     */
    private function merge(array $rows, array $old): array
    {
        $available = $rows;
        $unmatched = array_filter($old, static fn ($row) => !isset($row['review']));
        foreach (['exact', 'description', 'axes'] as $pass) {
            $key = static function (array $row) use ($pass): string {
                $source = $row['source'];
                $description = mb_strtolower($source['description'] ?? '');
                unset($source['description']);
                ksort($source);
                return serialize([$row['kind'], $pass === 'axes' ? '' : $description, $pass === 'description' ? [] : $source]);
            };
            $targets = $origins = [];
            foreach ($available as $index => $row) {
                $targets[$key($row)][] = $index;
            }
            foreach ($unmatched as $index => $row) {
                $origins[$key($row)][] = $index;
            }
            foreach ($origins as $identity => $indices) {
                if (count($indices) !== 1 || count($targets[$identity] ?? []) !== 1) {
                    continue;
                }
                $i = $indices[0];
                $j = $targets[$identity][0];
                if ($pass === 'axes' && isset($old[$i]['source']['description'], $rows[$j]['source']['description'])) {
                    continue;
                }
                foreach ($old[$i]['manual'] as $field => $value) {
                    if (!isset($rows[$j]['source'][$field])) {
                        $rows[$j]['manual'][$field] = $value;
                    } elseif ($rows[$j]['source'][$field] !== $value
                        && ($field === 'description' || (float) str_replace(',', '.', $value) !== (float) $rows[$j]['source'][$field])) {
                        continue;
                    }
                    unset($old[$i]['manual'][$field]);
                }
                unset($available[$j], $unmatched[$i]);
            }
        }
        foreach ($old as $row) {
            if ($row['manual'] !== []) {
                $reference = $row['review'] ?? $row['source']['description'] ?? self::reference($row['source']);
                $rows[] = self::row($row['kind'], [], $row['manual']) + ['review' => $reference];
            }
        }

        return $rows;
    }

    private static function reference(array $source): string
    {
        $values = [];
        foreach (['height' => 'H', 'width' => 'W', 'depth' => 'D', 'diameter' => 'Ø', 'weight' => ''] as $axis => $label) {
            if (isset($source[$axis])) {
                $values[] = trim($label . ' ' . $source[$axis] . ($axis === 'weight' ? ' kg' : ' cm'));
            }
        }
        return implode(', ', $values);
    }

    public static function linkedCount(array $groups): int
    {
        return count(array_filter($groups, static fn ($group) => $group['inventory'] !== ''));
    }

    /** Only editable fields may come from the browser, including for previews and autosaves. */
    public static function submitted(ObjectRecord $object, array $stored, array $data): array
    {
        $input = $data['measurement_groups'] ?? [];
        unset($data['measurement_groups']);
        if (!isset($stored['measurement_groups'])) {
            return $data;
        }
        $groups = $stored['measurement_groups'];
        $linked = self::linkedCount($groups);
        $count = max($linked, (int) ($data['number_of_parts'] ?? $stored['number_of_parts'] ?? 0));
        if ($count > 0) {
            $data['number_of_parts'] = (string) $count;
        }
        // A manually added part can remain on its own after a catalogue link disappears.
        $last = ($linked || count($groups) === 2 || $count > 1) ? $count : 0;
        $groups = array_slice($groups, 0, $last + 1);
        foreach (is_array($input) ? $input : [] as $number => $fields) {
            if (!is_int($number) || $number < 0 || $number > $last || !is_array($fields)) {
                continue;
            }
            $group = $groups[$number] ?? self::blankPart($object);
            if ($number && $group['inventory'] === '' && is_string($fields['name'] ?? null)) {
                $group['name'] = trim($fields['name']);
            }
            foreach ($group['rows'] as $index => $row) {
                foreach (['description', ...self::AXES] as $field) {
                    $value = $fields['rows'][$index][$field] ?? null;
                    if (!isset($row['source'][$field]) && is_string($value)) {
                        if (trim($value) === '') {
                            unset($group['rows'][$index]['manual'][$field]);
                        } else {
                            $group['rows'][$index]['manual'][$field] = trim($value);
                        }
                    }
                }
            }
            $groups[$number] = $group;
        }
        ksort($groups);
        $data['measurement_groups'] = $groups;

        return $data;
    }
}
