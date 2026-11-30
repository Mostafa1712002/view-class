<?php

namespace App\Modules\ReportsCenter\Reports\Students;

use App\Modules\ReportsCenter\Repositories\Contracts\PointsReportRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\StudentReport;

final class PointsReport extends StudentReport
{
    private const TYPES = ['grades', 'schools', 'school', 'classes'];

    public function __construct(private PointsReportRepository $points) {}

    public function filters(): array
    {
        return [
            'type' => ['kind' => 'segments', 'label' => 'points_type', 'default' => 'grades', 'options' => array_map(
                fn (string $type) => ['value' => $type, 'label' => __('reports_center.points_mode_'.$type)], self::TYPES,
            )],
            'school_ids' => ['kind' => 'radios', 'single' => true, 'disclosure' => true, 'except' => ['schools']],
        ];
    }

    public function rules(): array
    {
        return ['type' => 'sometimes|in:'.implode(',', self::TYPES)];
    }

    public function columns(ReportFilters $filters): array
    {
        return $this->columnsFor($filters->get('type', 'grades'), $this->points->calendars($filters));
    }

    public function rows(ReportFilters $filters): array
    {
        $type = $filters->get('type', 'grades');
        $calendars = $this->points->calendars($filters);
        $rows = $type === 'classes'
            ? $this->points->classes($filters, $calendars)
            : $this->points->students($filters, $calendars, $type);

        if ($type === 'grades') {
            $rows = $rows->sortBy('grade', SORT_NATURAL)->values();
        }
        if ($type === 'schools') {
            $rows = $rows->map(fn (array $row) => ['points' => $row['year_points']] + $row);
        }

        $ranks = [];
        $rows = $rows->take(ReportFilters::LIMIT)->map(function (array $row) use (&$ranks, $type) {
            $group = $type === 'grades' ? ($row['grade'] ?? '') : '';
            $ranks[$group] = ($ranks[$group] ?? 0) + 1;

            return ['rank' => $ranks[$group]] + $row;
        })->all();

        return $this->result($rows, $this->columnsFor($type, $calendars), $filters);
    }

    private function columnsFor(string $type, array $calendars): array
    {
        $columns = $this->makeColumns(match ($type) {
            'schools' => ['rank' => 'rank', 'student', 'points' => 'number', 'school'],
            'school' => ['rank' => 'rank', 'student', 'grade'],
            'classes' => ['rank' => 'rank', 'class', 'average_points' => 'number'],
            default => ['rank' => 'rank', 'school', 'student', 'grade', 'class', 'national_id', 'term_points' => 'number', 'year_points' => 'number'],
        });

        if ($type === 'school') {
            $columns[2]['label'] = __('reports_center.current_grade');
            $calendar = reset($calendars);
            foreach ($calendar['terms'] ?? [] as $term) {
                $column = $this->makeColumns(['term_'.$term->id => 'number'])[0];
                $columns[] = array_replace($column, ['label' => $term->name]);
            }
            $columns[] = $this->makeColumns(['year_points' => 'number'])[0];
        }

        return $columns;
    }
}
