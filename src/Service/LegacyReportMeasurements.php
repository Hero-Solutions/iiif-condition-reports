<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ObjectRecord;

/** Upgrade editable, flat report fields once. Finalized documents keep their original layout. */
final class LegacyReportMeasurements
{
    public static function convert(ObjectRecord $object, array $data, array $previous): array
    {
        $parts = is_array($data['measurement_parts'] ?? null) ? $data['measurement_parts'] : [];
        unset($data['measurement_parts']);
        $multiple = (int) ($data['number_of_parts'] ?? 0) > 1;
        $type = $object->getObjectType();
        $painting = $type === ObjectRecord::TYPE_PAINTING;
        $framed = $previous['Inclusief lijst'] ?? [];
        $full = $previous['Volledig'] ?? $previous[''] ?? [];
        $groups = [['inventory' => '', 'name' => '', 'rows' => []]];
        self::take($groups[0], $data, '_box', 'Box');
        self::take($groups[0], $data, '_full', $painting ? 'With frame' : 'Measurements', $painting ? $framed : $full);

        // The previous importer also copied the whole work into part 1.
        // Keep any extra fields, combining complementary entries for a single work.
        $count = $multiple ? (int) $data['number_of_parts'] : 1;
        for ($i = 1; $i <= $count; ++$i) {
            $values = is_array($parts[$i] ?? null) ? $parts[$i] : [];
            $index = $multiple ? $i : 0;
            if ($multiple) {
                $groups[$i] = ReportMeasurementDefaults::blankPart($object);
                $groups[$i]['name'] = (string) ($values['type'] ?? '');
            }
            self::take($groups[$index], $values, '_with_frame', 'With frame', $i === 1 ? $framed : []);
            self::take($groups[$index], $values, '_without_frame', 'Without frame', $i === 1 ? $full : []);
            self::take($groups[$index], $values, '_passe_partout', 'Passe-partout');
            self::take($groups[$index], $values, '_window_passe_partout', 'Window in the passe-partout');
            if ($multiple || $type !== ObjectRecord::TYPE_SCULPTURE) {
                self::take($groups[$index], $values, '', 'Measurements', $i === 1 && $type !== ObjectRecord::TYPE_SCULPTURE ? $full : []);
            }
        }
        $data['measurement_groups'] = $groups;

        return $data;
    }

    private static function take(array &$group, array &$fields, string $suffix, string $kind, array $imported = []): void
    {
        $manual = [];
        foreach (ReportMeasurementDefaults::AXES as $axis) {
            $key = $axis . $suffix;
            $value = trim((string) ($fields[$key] ?? ''));
            unset($fields[$key]);
            if ($value !== '' && $value !== (string) ($imported[$axis] ?? '')) {
                $manual[$axis] = $value;
            }
        }
        if ($manual === []) {
            return;
        }
        $index = array_search($kind, array_column($group['rows'], 'kind'), true);
        if ($index === false) {
            $group['rows'][] = ReportMeasurementDefaults::row($kind, [], $manual);
            return;
        }
        $existing = $group['rows'][$index]['manual'];
        $group['rows'][$index]['manual'] += $manual;
        $conflicts = array_diff_assoc(array_intersect_key($manual, $existing), $existing);
        if ($conflicts !== []) {
            $group['rows'][] = ReportMeasurementDefaults::row($kind, [], $conflicts) + ['review' => ''];
        }
    }
}
