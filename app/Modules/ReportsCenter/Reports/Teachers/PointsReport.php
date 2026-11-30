<?php

namespace App\Modules\ReportsCenter\Reports\Teachers;

use App\Modules\ReportsCenter\Repositories\Contracts\PointsReportRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\TeacherReportRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\TeacherReport;

final class PointsReport extends TeacherReport
{
    public function __construct(private TeacherReportRepository $teachers, private PointsReportRepository $points) {}

    public function filters(): array
    {
        return [
            'type' => $this->segments('points_type', 'schools', ['schools' => 'teacher_points_schools', 'school' => 'teacher_points_school']),
            'school_ids' => ['kind' => 'checklist', 'disclosure' => true, 'except' => ['schools']],
        ];
    }

    public function rules(): array
    {
        return ['type' => 'sometimes|in:schools,school'];
    }

    public function columns(ReportFilters $filters): array
    {
        return $this->makeColumns($filters->get('type', 'schools') === 'schools'
            ? ['rank' => 'rank', 'teacher_name', 'points' => 'number', 'school']
            : ['rank' => 'rank', 'teacher_name', 'national_id', 'school', 'current_term_points' => 'number', 'year_points' => 'number']);
    }

    public function rows(ReportFilters $filters): array
    {
        $calendars = $this->points->calendars($filters);
        $rows = $this->teachers->points($filters, $calendars)->values()->map(function ($teacher, $index) use ($calendars) {
            $calendar = $calendars[$teacher->school_id] ?? [];
            $year = $calendar['year'] ?? null;
            $term = $calendar['current_term'] ?? null;
            $yearPoints = $year?->start_date && $year?->end_date ? (int) $teacher->year_points : null;

            return [
                '_id' => $teacher->id, 'rank' => $index + 1, 'teacher_name' => $teacher->name, 'national_id' => $teacher->national_id,
                'school' => $teacher->school, 'points' => $yearPoints, 'year_points' => $yearPoints,
                'current_term_points' => $term?->start_date && $term?->end_date ? (int) $teacher->current_term_points : null,
            ];
        })->all();

        return $this->result($rows, $this->columns($filters), $filters);
    }
}
