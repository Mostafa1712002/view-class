<?php

namespace App\Modules\ReportsCenter\Reports\Students;

use App\Models\Attendance;
use App\Modules\ReportsCenter\Support\ReportFilters;

final class AggregateReport extends AttendanceRecordsReport
{
    protected const KIND = 'all';

    private const COUNT_COLUMNS = [
        'day_presence', 'day_excused', 'day_unexcused', 'day_absent', 'day_late', 'period_late',
        'period_excused', 'period_unexcused', 'period_absent', 'notified_count',
    ];

    public function filters(): array
    {
        return ['period' => ['kind' => 'period']] + $this->placementFilters() + $this->searchFilters() + [
            'school_ids' => ['kind' => 'radios', 'label' => 'school', 'advanced' => true, 'single' => true, 'optional' => true],
            'measure' => ['kind' => 'select', 'label' => 'aggregate_measure', 'advanced' => true, 'options' => array_map(
                fn ($value) => ['value' => $value, 'label' => __("reports_center.aggregate_measures.$value")],
                ['all', 'unexcused', 'excused', 'late', 'present'],
            )],
            'recalculate' => ['kind' => 'rerun', 'label' => 'recalculate'],
        ];
    }

    public function rules(): array
    {
        return array_diff_key(parent::rules(), array_flip(['type', 'hide_inactive']))
            + ['measure' => 'sometimes|in:all,unexcused,excused,late,present'];
    }

    public function columns(ReportFilters $filters): array
    {
        $columns = $this->makeColumns([
            'student_name', 'grade', 'class', 'day_presence' => 'number', 'day_excused' => 'number',
            'day_unexcused' => 'number', 'day_absent' => 'number', 'absence_percent' => 'percent',
            'day_late' => 'number', 'period_late' => 'number', 'period_excused' => 'number',
            'period_unexcused' => 'number', 'period_absent' => 'number', 'notified_count' => 'number',
        ]);
        $columns[7]['decimals'] = 1;
        $details = $this->makeColumns(['details' => 'button'])[0];
        $columns[] = $this->drillColumn($details, 'records', 'student_id');

        return $columns;
    }

    public function rows(ReportFilters $filters): array
    {
        $records = $this->attendance->aggregate($filters);
        $placements = $this->attendance->placements($records->pluck('student_id'), $filters);
        $rows = $records->map(function (Attendance $record) use ($placements) {
            $counts = [];
            foreach (self::COUNT_COLUMNS as $column) {
                $counts[$column] = (int) $record->$column;
            }
            $counts['absence_percent'] = $this->absenceRate($counts);
            $counts['notified_count'] = $counts['notified_count'] ?: null;

            return [
                '_id' => "student-{$record->student_id}",
                'student_id' => $record->student_id,
                'student_name' => $record->student_name,
                'details' => __('reports_center.details'),
            ] + ($placements[$record->student_id] ?? ['grade' => null, 'class' => null]) + $counts;
        })->all();

        $totals = [];
        foreach (self::COUNT_COLUMNS as $column) {
            $totals[$column] = array_sum(array_column($rows, $column));
        }
        $totals['absence_percent'] = $this->absenceRate($totals);
        $totals['notified_count'] = $totals['notified_count'] ?: null;

        return $this->result($rows, $this->columns($filters), $filters, totals: $totals, notes: [
            __('reports_center.attendance_note'), __('reports_center.aggregate_totals_note'),
        ]);
    }

    private function absenceRate(array $counts): ?float
    {
        $days = $counts['day_presence'] + $counts['day_absent'];

        return $days > 0 ? round(100 * $counts['day_absent'] / $days, 1) : null;
    }
}
