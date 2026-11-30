<?php

namespace App\Modules\ReportsCenter\Reports\Teachers;

use App\Modules\ReportsCenter\Repositories\Contracts\TeacherReportRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\TeacherScheduleRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\TeacherReport;

final class PeriodRecordingReport extends TeacherReport
{
    public function __construct(private TeacherReportRepository $teachers, private TeacherScheduleRepository $schedule) {}

    public function filters(): array
    {
        return parent::filters() + ['school_ids' => ['kind' => 'checklist']];
    }

    public function columns(ReportFilters $filters): array
    {
        $columns = $this->makeColumns(['teacher_name', 'username', 'national_id', 'school', 'scheduled_periods' => 'number',
            'recorded_periods' => 'bar', 'unrecorded_periods' => 'number']);
        $columns[5]['count_bar'] = true;

        return $columns;
    }

    public function rows(ReportFilters $filters): array
    {
        $teachers = $this->teachers->teachers($filters);
        $counts = $this->schedule->recording($filters, $teachers);
        $rows = $teachers->map(function ($teacher) use ($counts) {
            $scheduled = $counts[$teacher->id]['scheduled'] ?? 0;
            $recorded = $counts[$teacher->id]['recorded'] ?? 0;
            $missing = $scheduled - $recorded;

            return [
                '_id' => $teacher->id, 'teacher_name' => $teacher->name, 'username' => $teacher->username,
                'national_id' => $teacher->national_id, 'school' => $teacher->school, 'scheduled_periods' => $scheduled,
                'recorded_periods' => $recorded, 'unrecorded_periods' => $missing,
                '_bars' => ['recorded_periods' => $this->rate($recorded, $scheduled) ?? 0],
                '_danger' => $missing > 0 ? ['teacher_name', 'unrecorded_periods'] : [],
            ];
        })->all();
        $columns = $this->columns($filters);

        return $this->result($rows, $columns, $filters, totals: $this->totals($rows, $columns), notes: [__('reports_center.attendance_note')]);
    }
}
