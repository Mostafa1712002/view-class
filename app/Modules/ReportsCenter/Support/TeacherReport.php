<?php

namespace App\Modules\ReportsCenter\Support;

use App\Modules\ReportsCenter\Reports\Contracts\Report;

abstract class TeacherReport extends ReportDefinition implements Report
{
    public function drills(): array
    {
        return [];
    }

    public function filters(): array
    {
        return ['period' => ['kind' => 'period']] + $this->searchFilters();
    }

    public function rules(): array
    {
        return [
            'section_id' => 'nullable|integer|min:1',
            'class_id' => 'nullable|integer|min:1',
            'name' => 'nullable|string|max:255',
            'national_id' => 'nullable|string|max:255',
            'username' => 'nullable|string|max:255',
            'teacher_ids' => 'sometimes|array|max:'.ReportFilters::LIMIT,
            'teacher_ids.*' => 'integer|min:1',
        ];
    }

    protected function searchFilters(): array
    {
        return array_fill_keys(['name', 'national_id', 'username'], ['kind' => 'search', 'advanced' => true]);
    }

    protected function segments(string $label, string $default, array $choices): array
    {
        return ['kind' => 'segments', 'label' => $label, 'default' => $default,
            'options' => collect($choices)->map(fn ($key, $value) => ['value' => $value, 'label' => __("reports_center.$key")])->values()->all()];
    }

    protected function teacherColumns(array $fields, array $drills = []): array
    {
        return array_map(function (array $column) use ($drills) {
            $key = $column['key'];

            return isset($drills[$key]) ? $this->drillColumn($column, $drills[$key], 'teacher_id') : $column;
        }, $this->makeColumns($fields));
    }

    protected function totals(array $rows, array $columns): array
    {
        $totals = [];
        foreach ($columns as $column) {
            $values = array_column($rows, $column['key']);
            $values = array_filter($values, 'is_numeric');
            $totals[$column['key']] = match ($column['type']) {
                'percent' => $values ? round(array_sum($values) / count($values), 2) : null,
                'link', 'number', 'bar' => $values ? array_sum($values) : null,
                default => null,
            };
        }

        return $totals;
    }

    protected function summary(\App\Models\User $teacher, int $subjects, int $classes): array
    {
        return collect(['school' => $teacher->school, 'teacher_name' => $teacher->name, 'active_subjects' => $subjects,
            'class_count' => $classes])->map(fn ($value, $key) => ['label' => __("reports_center.$key"), 'value' => $value])->values()->all();
    }

    protected function rate(int $numerator, int $denominator): ?float
    {
        return $denominator > 0 ? round(100 * $numerator / $denominator, 2) : null;
    }
}
