<?php

namespace App\Modules\ReportsCenter\Reports\Teachers;

use App\Modules\ReportsCenter\Repositories\Contracts\TeacherActivityRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\TeacherReportRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\TeacherItems;
use App\Modules\ReportsCenter\Support\TeacherReport;

final class VirtualAttendanceReport extends TeacherReport
{
    public function __construct(
        private TeacherReportRepository $teachers,
        private TeacherActivityRepository $activity,
        private TeacherItems $items,
    ) {}

    public function columns(ReportFilters $filters): array
    {
        return $this->teacherColumns(['teacher_name', 'school', 'scheduled_classes' => 'link', 'executed_classes' => 'number',
            'unexecuted_classes' => 'number', 'execution_rate' => 'percent', 'attendees' => 'number', 'last_class' => 'datetime'],
            ['scheduled_classes' => 'virtual-classes']);
    }

    public function rows(ReportFilters $filters): array
    {
        $teachers = $this->teachers->teachers($filters);
        $totals = $this->activity->virtualTotals($filters, $teachers);
        $rows = $teachers->filter(fn ($teacher) => $totals->has($teacher->id))->map(function ($teacher) use ($totals) {
            $row = $totals[$teacher->id];

            return [
                '_id' => $teacher->id, 'teacher_id' => $teacher->id, 'teacher_name' => $teacher->name,
                'school' => $teacher->school, 'scheduled_classes' => (int) $row->scheduled, 'executed_classes' => (int) $row->executed,
                'unexecuted_classes' => (int) $row->scheduled - (int) $row->executed,
                'execution_rate' => $this->rate($row->executed, $row->scheduled), 'attendees' => (int) $row->attendees, 'last_class' => $row->last_class,
            ];
        })->values()->all();

        return $this->result($rows, $this->columns($filters), $filters);
    }

    public function drills(): array
    {
        return ['virtual-classes' => fn ($filters, $params) => $this->items->listing('virtual-classes', $filters, $params, ['host' => true])];
    }
}
