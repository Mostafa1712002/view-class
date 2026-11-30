<?php

namespace App\Modules\ReportsCenter\Support;

abstract class ReportDefinition
{
    protected function placementFilters(): array
    {
        return [
            'section_id' => ['kind' => 'select', 'all' => 'all_sections'],
            'class_id' => ['kind' => 'select', 'all' => 'all_classes', 'depends' => 'section_id'],
        ];
    }

    protected function makeColumns(array $fields): array
    {
        $columns = [];
        foreach ($fields as $key => $type) {
            if (is_int($key)) {
                $key = $type;
                $type = 'text';
            }

            $columns[] = [
                'key' => $key,
                'label' => __("reports_center.$key"),
                'type' => $type,
                'sortable' => $type !== 'button',
                'default_visible' => true,
                'group' => null,
                'drill' => null,
                'drill_params' => [],
            ];
        }

        return $columns;
    }

    protected function drillColumn(array $column, string $drill, string $param): array
    {
        $column['drill'] = $drill;
        $column['drill_params'] = [$param];

        return $column;
    }

    protected function result(array $rows, array $columns, ReportFilters $filters, array $meta = [], ?array $totals = null, array $notes = []): array
    {
        return [
            'columns' => $columns,
            'rows' => $rows,
            'totals' => $totals,
            'notes' => [...$notes, ...$filters->notes],
            'meta' => $meta + [
                'from' => $filters->from,
                'to' => $filters->to,
                'count' => count($rows),
                'selectable' => false,
                'period_warnings' => $filters->notes,
            ],
        ];
    }
}
