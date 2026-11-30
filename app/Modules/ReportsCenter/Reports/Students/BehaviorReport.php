<?php

namespace App\Modules\ReportsCenter\Reports\Students;

use App\Modules\ReportsCenter\Repositories\Contracts\StudentDetailsRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\StudentReport;

final class BehaviorReport extends StudentReport
{
    public function __construct(private StudentDetailsRepository $details) {}

    public function columns(ReportFilters $filters): array
    {
        return $this->makeColumns(['name', 'grade', 'class', 'behavior', 'behavior_action', 'points' => 'number',
            'date' => 'datetime', 'recorded_by', 'note', 'notified_parent' => 'badge']);
    }

    public function rows(ReportFilters $filters): array
    {
        $rows = $this->details->behavior($filters)->map(fn (array $record) => [
            '_id' => $record['id'],
            'name' => $record['student_name'],
            'grade' => $record['grade'] ?? null,
            'class' => $record['class'] ?? null,
            'behavior' => $record['behavior_name'],
            'behavior_action' => $record['action_name'],
            'points' => (int) $record['points'],
            'date' => $record['created_at'],
            'recorded_by' => $record['recorder_name'],
            'note' => $record['note'],
            'notified_parent' => __($record['notified_parent'] ? 'reports_center.yes' : 'reports_center.no'),
        ]);

        return $this->result($rows->all(), $this->columns($filters), $filters);
    }
}
