<?php

declare(strict_types=1);

namespace App\Datahub;

use SimpleXMLElement;

final class LidoMeasurements
{
    private const NS = 'http://www.lido-schema.org';
    private const AXES = ['height', 'width', 'depth'];
    private const TYPES = [
        'hoogte' => 'height', 'height' => 'height',
        'breedte' => 'width', 'width' => 'width',
        'diepte' => 'depth', 'depth' => 'depth',
        'diameter' => 'diameter', 'gewicht' => 'weight', 'weight' => 'weight',
    ];

    /** @return list<array{extent: string, description: string, display: string, values: array<string, string>}> */
    public function extract(SimpleXMLElement $record, string $language): array
    {
        $groups = [];
        foreach ($this->metadata($record, $language) as $metadata) {
            foreach ($metadata->objectIdentificationWrap->objectMeasurementsWrap->objectMeasurementsSet ?? [] as $set) {
                $measurements = $set->objectMeasurements;
                $extent = trim((string) $measurements->extentMeasurements);
                $description = trim((string) $measurements->qualifierMeasurements);
                $display = trim((string) $set->displayObjectMeasurements);
                // KMSKA repeats the outer set per axis. Never combine different
                // positions, named parts or display strings just because the extent matches.
                $key = serialize([$extent, $description, $display]);
                $groups[$key] ??= compact('extent', 'description', 'display') + ['items' => []];
                foreach ($measurements->measurementsSet ?? [] as $measurement) {
                    $groups[$key]['items'][] = [
                        'type' => mb_strtolower(trim((string) $measurement->measurementType)),
                        'value' => trim((string) $measurement->measurementValue),
                        'unit' => (string) $measurement->measurementUnit,
                    ];
                }
            }
        }

        $result = [];
        foreach ($groups as $group) {
            $items = $group['items'];
            unset($group['items']);
            foreach ($this->values($items, $group['display']) as $values) {
                $result[] = $group + ['values' => $values];
            }
        }

        return $result;
    }

    /** Direct TMS part numbers from the whole record, in catalogue order. */
    public function parts(SimpleXMLElement $record, string $language): array
    {
        $numbers = [];
        foreach ($this->metadata($record, $language) as $metadata) {
            foreach ($metadata->objectRelationWrap->relatedWorksWrap->relatedWorkSet ?? [] as $relation) {
                $type = $relation->relatedWorkRelType;
                $whole = false;
                foreach ($type->term ?? [] as $term) {
                    $whole = $whole || mb_strtolower(trim((string) $term)) === 'geheel';
                }
                foreach ($type->conceptID ?? [] as $id) {
                    $whole = $whole || trim((string) $id) === 'http://purl.org/dc/terms/hasPart';
                }
                if (!$whole) {
                    continue;
                }
                foreach ($relation->relatedWork->object->objectID ?? [] as $id) {
                    $attributes = $id->attributes(self::NS);
                    $number = trim((string) $id);
                    if ((string) $attributes->type === 'local' && (string) $attributes->source === 'TMS' && $number !== '') {
                        $numbers[$number] = $number;
                    }
                }
            }
        }

        return array_values($numbers);
    }

    private function metadata(SimpleXMLElement $record, string $language): iterable
    {
        $record->registerXPathNamespace('measurement', self::NS);
        foreach ($record->xpath('.//measurement:descriptiveMetadata') ?: [] as $metadata) {
            if ((string) $metadata->attributes('http://www.w3.org/XML/1998/namespace')->lang === $language) {
                yield $metadata->children(self::NS);
            }
        }
    }

    /** @return list<array<string, string>> Lengths in cm, weights in kg. */
    private function values(array $items, string $display): array
    {
        $count = count(array_filter($items, static fn (array $item): bool => $item['type'] === '' || in_array(self::TYPES[$item['type']] ?? null, self::AXES, true)));
        $position = 0;
        $provided = $values = $extra = [];
        foreach ($items as $item) {
            $axis = self::TYPES[$item['type']] ?? null;
            if ($item['type'] === '' || in_array($axis, self::AXES, true)) {
                if ($item['type'] === '' && in_array($count, [2, 3], true)) {
                    $axis = self::AXES[$position];
                }
                ++$position;
            }
            if ($axis === null || $item['value'] === '') {
                continue;
            }
            $provided[$axis] = true;
            $value = $this->convert($item['value'], $item['unit'], $axis === 'weight');
            if ($value !== null) {
                if (isset($values[$axis]) && $values[$axis] !== $value) {
                    // No registration ID in LIDO. Preserve competing readings separately.
                    $extra[$axis . ':' . $value] = [$axis => $value];
                } else {
                    $values[$axis] = $value;
                }
            }
        }

        if ($extra !== []) {
            // Conflicting axes with the very same public identifiers cannot be
            // paired reliably. Keep each reading without manufacturing a tuple.
            $separate = [];
            foreach ($values as $axis => $value) {
                $separate[] = [$axis => $value];
            }
            return [...$separate, ...array_values($extra)];
        }
        if (!isset($provided['diameter'])) {
            $values += array_diff_key($this->displayDimensions($display), $provided);
        }

        return $values === [] ? [] : [$values];
    }

    /** @return array<string, string> */
    private function displayDimensions(string $display): array
    {
        $number = '\\d+(?:[.,]\\d+)?';
        // Only a plain H × W (× D) with a stated unit; no guesses about prose or units.
        if (!preg_match('/^\\s*(' . $number . ')\\s*[x×]\\s*(' . $number . ')(?:\\s*[x×]\\s*(' . $number . '))?\\s*([a-z]+)\\s*$/iu', $display, $matches)) {
            return [];
        }

        $values = [];
        foreach (self::AXES as $index => $axis) {
            if ($matches[$index + 1] !== '') {
                $value = $this->convert($matches[$index + 1], $matches[4], false);
                if ($value !== null) {
                    $values[$axis] = $value;
                }
            }
        }

        return $values;
    }

    private function convert(string $value, string $unit, bool $weight): ?string
    {
        $value = str_replace(',', '.', trim($value));
        if (!is_numeric($value)) {
            return null;
        }

        $unit = mb_strtolower(trim($unit));
        $factor = $weight ? match ($unit) {
            'kg', 'kilogram', 'kilograms', 'kilogrammen' => 1,
            'g', 'gram', 'grams', 'grammen' => 0.001,
            default => null,
        } : match ($unit) {
            'mm', 'millimeter', 'millimeters', 'millimetre', 'millimetres' => 0.1,
            'cm', 'centimeter', 'centimeters', 'centimetre', 'centimetres' => 1,
            'dm', 'decimeter', 'decimeters', 'decimetre', 'decimetres' => 10,
            'm', 'meter', 'meters', 'metre', 'metres' => 100,
            'in', 'inch', 'inches' => 2.54,
            'ft', 'foot', 'feet' => 30.48,
            default => null,
        };

        if ($factor === null) {
            return null;
        }

        return (string) ((float) $value * $factor);
    }
}
