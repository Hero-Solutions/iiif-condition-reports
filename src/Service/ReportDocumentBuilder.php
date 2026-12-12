<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Report;
use App\Entity\ProjectObject;
use App\Entity\ReportActor;
use App\Value\ActorRole;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ReportDocumentBuilder
{
    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @param list<ReportActor> $actors
     * @return array<string, string>
     */
    public function contextDetails(Report $report, ?ProjectObject $projectObject, array $actors): array
    {
        $parties = [ActorRole::OWNER_LENDER => [], ActorRole::BORROWER => []];

        foreach ($actors as $assignment) {
            if (isset($parties[$assignment->getRole()])) {
                $parties[$assignment->getRole()][] = $assignment->getActor()->getName();
            }
        }

        return array_filter([
            'projects.reference_code' => $report->getProject()?->getReferenceCode(),
            'projects.room' => $projectObject?->getRoom(),
            'projects.start_date' => $report->getProject()?->getStartDate()?->format('d/m/Y'),
            'projects.end_date' => $report->getProject()?->getEndDate()?->format('d/m/Y'),
            'actor_role.owner_lender' => implode("\n", array_unique($parties[ActorRole::OWNER_LENDER])),
            'actor_role.borrower' => implode("\n", array_unique($parties[ActorRole::BORROWER])),
            'reports.object_notes' => $projectObject?->getNotes(),
        ], static fn (?string $value): bool => $value !== null && trim($value) !== '');
    }

    /**
     * @param array<string, mixed> $definition
     *
     * @return list<array{title: string, blocks: list<array{title: string, rows: list<array{label: string, values: list<string>}>>}>
     */
    public function sections(Report $report, array $definition): array
    {
        $data = $report->getData();
        $sections = [];
        $measurements = $this->measurementSection($definition, $data);

        if ($measurements !== null) {
            $sections[] = $measurements;
        }

        foreach ([
            'materials' => 'reports.section_materials',
            'condition' => 'reports.section_condition',
            'recommendations' => 'reports.section_recommendations',
        ] as $key => $title) {
            $section = $definition['sections'][$key] ?? null;

            if (!is_array($section)) {
                continue;
            }

            $blocks = $this->blocks($section, $data);

            if ($blocks !== []) {
                $sections[] = [
                    'title' => $this->translator->trans($title),
                    'blocks' => $blocks,
                ];
            }
        }

        return $sections;
    }

    /**
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $data
     *
     * @return array{title: string, blocks: list<array{title: string, rows: list<array{label: string, values: list<string>}>>}|null
     */
    private function measurementSection(array $definition, array $data): ?array
    {
        $rows = [];
        $numberOfParts = $data['number_of_parts'] ?? null;

        if ($this->hasValue($numberOfParts)) {
            $rows[] = $this->row('reports.number_of_parts', [(string) $numberOfParts]);
        }

        $measurements = $definition['measurements'] ?? [];

        if (isset($data['measurement_groups'])) {
            array_push($rows, ...$this->groupedMeasurements($data['measurement_groups']));
        } elseif (is_array($measurements)) {
            // Finalized reports from before grouped measurements keep their original rendering.
            $measurement = $this->measurementRow($measurements, $data, 'Measurements');
            if ($measurement !== null) {
                $rows[] = $measurement;
            }

            $partCount = (int) $numberOfParts;
            $parts = $partCount >= ($measurements['minimum_parts'] ?? 1) && is_array($data['measurement_parts'] ?? null)
                ? $data['measurement_parts']
                : [];
            ksort($parts, SORT_NUMERIC);
            foreach ($parts as $number => $part) {
                if (!is_array($part) || !ctype_digit((string) $number) || $number < 1 || $number > $partCount) {
                    continue;
                }

                foreach ($measurements['repeat'] ?? [] as $group) {
                    $measurement = $this->measurementRow($group, $part, '');
                    if ($measurement !== null) {
                        $partLabel = $this->translator->trans('reports.measurement_part', ['%number%' => $number]);
                        $measurement['label'] = $partLabel . ($measurement['label'] !== '' ? ' — ' . $measurement['label'] : '');
                        $rows[] = $measurement;
                    }
                }
            }
        }

        if ($rows === []) {
            return null;
        }

        return [
            'title' => $this->translator->trans('reports.tab_measurements'),
            'blocks' => [[
                'title' => '',
                'rows' => $rows,
            ]],
        ];
    }

    private function groupedMeasurements(array $groups): array
    {
        $rows = [];
        foreach ($groups as $number => $group) {
            $title = $number === 0 ? $this->translator->trans('reports.whole_work')
                : $this->translator->trans('reports.measurement_part', ['%number%' => $number]);
            $title = implode(' — ', array_filter([$title, $group['inventory'], $group['name']], 'strlen'));
            $start = count($rows);
            foreach ($group['rows'] as $reading) {
                $values = $reading['source'] + $reading['manual'];
                $items = ['height' => 'Height', 'width' => 'Width'];
                if (isset($values['depth'])) {
                    $items['depth'] = 'Depth';
                }
                $items += ['diameter' => 'Diameter', 'weight' => 'Weight'];
                $row = $this->measurementRow(['items' => $items], $values, '');
                if ($row === null && empty($values['description'])) {
                    continue;
                }
                $labels = [$title];
                if ($reading['kind'] !== 'Measurements') {
                    $labels[] = $this->translator->trans($reading['kind']);
                }
                if (isset($values['description'])) {
                    $labels[] = $values['description'];
                }
                if (isset($reading['review'])) {
                    $labels[] = trim($this->translator->trans('reports.manual_measurement') . ' ' . $reading['review']);
                }
                $rows[] = ['label' => implode(' — ', $labels), 'values' => $row['values'] ?? []];
            }
            if ($number > 0 && $start === count($rows) && ($group['name'] !== '' || $group['inventory'] !== '')) {
                $rows[] = ['label' => $title, 'values' => []];
            }
        }

        return $rows;
    }

    private function measurementRow(array $group, array $data, string $fallbackLabel): ?array
    {
        $dimensions = [];
        $values = [];
        $label = $this->translation(($group['header'] ?? '') ?: $fallbackLabel);
        $hasDimension = false;
        $specification = null;

        foreach ($group['items'] ?? [] as $name => $fieldLabel) {
            $value = $data[$name] ?? null;
            if (preg_match('/^(height|width|depth)(?:_|$)/', $name, $matches)) {
                $filled = $this->hasValue($value);
                $dimensions[$matches[1]] = $filled ? (string) $value : '—';
                $hasDimension = $hasDimension || $filled;
            } elseif ($this->hasValue($value)) {
                if ($name === 'type') {
                    $label = $specification = (string) $value;
                } else {
                    $unit = str_starts_with($name, 'weight') ? ' kg' : ($name === 'diameter' ? ' cm' : '');
                    $values[] = $this->translation($fieldLabel) . ': ' . $value . $unit;
                }
            }
        }

        if ($hasDimension) {
            $ordered = [];
            foreach (['height', 'width', 'depth'] as $axis) {
                if (isset($dimensions[$axis])) {
                    $ordered[] = $dimensions[$axis];
                }
            }
            array_unshift($values, implode(' × ', $ordered) . ' cm');
        }

        if ($values === [] && $specification !== null) {
            return $this->row($fallbackLabel, [$specification]);
        }

        return $values !== [] ? ['label' => $label, 'values' => $values] : null;
    }

    /**
     * @param array<string, mixed> $section
     * @param array<string, mixed> $data
     *
     * @return list<array{title: string, rows: list<array{label: string, values: list<string>}>>
     */
    private function blocks(array $section, array $data): array
    {
        $blocks = [];

        foreach ($section['blocks'] ?? [] as $block) {
            if (!is_array($block)) {
                continue;
            }

            $rows = [];
            $presence = $this->presence($block, $data);

            if ($presence !== null) {
                $rows[] = $this->row('reports.presence', [$this->translator->trans('reports.' . $presence)]);
            }

            $picker = $block['treatment_picker'] ?? null;
            if ($presence !== 'absent') {
                foreach ($block['groups'] ?? [] as $group) {
                    if (!is_array($group) || ($group['heading'] ?? false) === true) {
                        continue;
                    }

                    if (!array_all($group['requires'] ?? [], fn (string $name): bool => $this->fieldSelected(['name' => $name], $data))) {
                        continue;
                    }

                    $values = $this->groupValues($group, $data);
                    $selectedTreatment = $picker !== null && isset($group['treatment'])
                        && $this->hasValue($data[$group['treatment']['selected_name']] ?? null);

                    if ($values !== [] || $selectedTreatment) {
                        $rows[] = $this->row($group['title'] ?? 'reports.section', $values);
                    }
                }

                if ($picker !== null) {
                    foreach ((array) ($data[$picker['data_key']] ?? []) as $treatment) {
                        $name = is_array($treatment) ? ($treatment['name'] ?? null) : null;
                        if (is_string($name) && trim($name) !== '') {
                            $rows[] = ['label' => $name, 'values' => $this->groupValues($picker['custom_group'], $treatment)];
                        }
                    }
                }
            }

            $note = $data['__note_block_' . ($block['id'] ?? '')] ?? null;

            if ($this->hasValue($note)) {
                $rows[] = $this->row('reports.remarks', [(string) $note]);
            }

            if ($rows !== []) {
                $blocks[] = [
                    'title' => $this->translation($block['title'] ?? ''),
                    'rows' => $rows,
                ];
            }
        }

        return $blocks;
    }

    /**
     * @param array<string, mixed> $block
     * @param array<string, mixed> $data
     */
    private function presence(array $block, array $data): ?string
    {
        $presence = $block['presence'] ?? null;

        if (!is_array($presence)) {
            return null;
        }

        foreach (['present', 'absent'] as $state) {
            $field = $presence[$state] ?? null;

            if (is_array($field) && $this->fieldSelected($field, $data)) {
                return $state;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $group
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    private function groupValues(array $group, array $data): array
    {
        $directInput = $group['direct_input'] ?? null;

        if (is_array($directInput)) {
            $value = $data[$directInput['name'] ?? ''] ?? null;

            return $this->hasValue($value) ? [(string) $value] : [];
        }

        $values = [];

        if (($group['condition'] ?? false) === true) {
            $values = array_merge(
                $values,
                $this->selectedValues($group['rating_fields'] ?? [], $data),
            );
        }

        $treatment = $group['treatment'] ?? null;

        if (is_array($treatment)) {
            $values = array_merge($values, $this->selectedValues($treatment['status_fields'] ?? [], $data));
            $date = $data[$treatment['date_name'] ?? ''] ?? null;
            $hours = $data[$treatment['hours_name'] ?? ''] ?? null;
            $details = $data[$treatment['detail_name'] ?? ''] ?? null;

            if ($this->hasValue($date)) {
                $values[] = $this->translator->trans('reports.treatment_date') . ': ' . $date;
            }

            if ($this->hasValue($hours)) {
                $values[] = $this->translator->trans('reports.number_of_hours') . ': ' . $hours;
            }

            if ($this->hasValue($details)) {
                $values[] = $this->translator->trans('reports.further_explanation') . ': ' . $details;
            }

            return $values;
        }

        return array_merge($values, $this->selectedValues($group['fields'] ?? [], $data));
    }

    /**
     * @param mixed                $fields
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    private function selectedValues(mixed $fields, array $data): array
    {
        if (!is_array($fields)) {
            return [];
        }

        $values = [];

        foreach ($fields as $field) {
            if (!is_array($field) || !$this->fieldSelected($field, $data)) {
                continue;
            }

            $name = (string) ($field['name'] ?? '');
            $customValue = ($field['type'] ?? '') === 'checkbox_custom'
                ? ($data[$name . '_text'] ?? null)
                : ($data[$name] ?? null);

            if (($field['open_custom'] ?? false) === true && $this->hasValue($customValue)) {
                $values[] = (string) $customValue;
                continue;
            }

            $label = $this->translation($field['label'] ?? '');

            if ($label !== '') {
                $values[] = $label;
            }
        }

        return array_values(array_unique($values));
    }

    /**
     * @param array<string, mixed> $field
     * @param array<string, mixed> $data
     */
    private function fieldSelected(array $field, array $data): bool
    {
        $name = (string) ($field['name'] ?? '');

        return $name !== '' && (
            $this->hasValue($data[$name] ?? null)
            || $this->hasValue($data['__enabled_' . $name] ?? null)
            || $this->hasValue($data[$name . '_text'] ?? null)
        );
    }

    /**
     * @param mixed $label
     * @param list<string> $values
     *
     * @return array{label: string, values: list<string>}
     */
    private function row(mixed $label, array $values): array
    {
        return [
            'label' => $this->translation($label),
            'values' => $values,
        ];
    }

    private function translation(mixed $value): string
    {
        return is_string($value) && $value !== '' ? $this->translator->trans($value) : '';
    }

    private function hasValue(mixed $value): bool
    {
        if (is_string($value)) {
            return trim($value) !== '';
        }

        return $value !== null && $value !== false && $value !== '';
    }
}
