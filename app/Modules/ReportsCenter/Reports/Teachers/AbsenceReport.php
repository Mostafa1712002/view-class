<?php

namespace App\Modules\ReportsCenter\Reports\Teachers;

use App\Modules\ReportsCenter\Repositories\Contracts\TeacherReportRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\TeacherReport;

final class AbsenceReport extends TeacherReport
{
    public function __construct(private TeacherReportRepository $teachers) {}

    public function filters(): array
    {
        return parent::filters() + [
            'type' => $this->segments('absence_type', 'period', ['day' => 'absence_day', 'period' => 'absence_period']),
            'display' => $this->segments('display_type', 'all', ['all' => 'display_all', 'absence' => 'display_absence',
                'presence' => 'display_presence']) + ['advanced' => true],
        ];
    }

    public function rules(): array
    {
        return parent::rules() + ['type' => 'sometimes|in:day,period', 'display' => 'sometimes|in:all,absence,presence'];
    }

    public function columns(ReportFilters $filters): array
    {
        $columns = $this->makeColumns(['name', 'phone', 'excused_count' => 'number',
            'unexcused_count' => 'number', 'total_count' => 'number', 'day_presence' => 'number']);
        $type = __('reports_center.absence_'.$filters->get('type', 'period'));
        foreach ([2, 3, 4] as $index) {
            $columns[$index]['label'] = __('reports_center.'.$columns[$index]['key'], ['type' => $type]);
        }

        return $columns;
    }

    public function rows(ReportFilters $filters): array
    {
        $rows = $this->teachers->absence($filters)->map(fn ($teacher) => [
            '_id' => $teacher->id, 'name' => $teacher->name, 'phone' => $teacher->phone,
            'excused_count' => (int) $teacher->excused_count,
            'unexcused_count' => (int) $teacher->total_count - (int) $teacher->excused_count,
            'total_count' => (int) $teacher->total_count, 'day_presence' => (int) $teacher->day_presence,
        ])->all();

        return $this->result($rows, $this->columns($filters), $filters, notes: [__('reports_center.attendance_note')]);
    }
}
