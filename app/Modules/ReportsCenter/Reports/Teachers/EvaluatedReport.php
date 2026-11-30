<?php

namespace App\Modules\ReportsCenter\Reports\Teachers;

use App\Modules\ReportsCenter\Repositories\Contracts\TeacherReportRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\TeacherItems;
use App\Modules\ReportsCenter\Support\TeacherReport;

final class EvaluatedReport extends TeacherReport
{
    public function __construct(private TeacherReportRepository $teachers, private TeacherItems $items) {}

    public function columns(ReportFilters $filters): array
    {
        return $this->teacherColumns(['teacher_name', 'school', 'evaluation_count' => 'link', 'average_rate' => 'percent',
            'last_evaluation' => 'date', 'last_grade'], ['evaluation_count' => 'evaluations']);
    }

    public function rows(ReportFilters $filters): array
    {
        $rows = $this->teachers->evaluations($filters)->map(fn ($row) => [
            '_id' => $row->teacher_id, 'teacher_id' => $row->teacher_id, 'teacher_name' => $row->name, 'school' => $row->school,
            'evaluation_count' => (int) $row->evaluation_count,
            'average_rate' => $row->average_rate === null ? null : round((float) $row->average_rate, 2),
            'last_evaluation' => substr($row->evaluated_at, 0, 10), 'last_grade' => $row->grade_label,
        ])->all();

        return $this->result($rows, $this->columns($filters), $filters);
    }

    public function drills(): array
    {
        return ['evaluations' => $this->evaluations(...)];
    }

    private function evaluations(ReportFilters $filters, array $params): array
    {
        $teacher = $this->items->findTeacher($filters, $params);
        $columns = $this->makeColumns(['evaluation_form', 'evaluator', 'date' => 'date', 'score', 'evaluation_rate' => 'percent',
            'evaluation_grade', 'status' => 'badge', 'view_item' => 'button']);
        $rows = $teacher ? $this->teachers->evaluations($filters, $teacher)->map(fn ($row) => [
            '_id' => $row->id, 'evaluation_form' => $row->form, 'evaluator' => $row->evaluator,
            'date' => substr($row->evaluated_at, 0, 10),
            'score' => $row->total_score === null || $row->max_score === null ? null : (float) $row->total_score.' / '.(float) $row->max_score,
            'evaluation_rate' => $row->percentage === null ? null : (float) $row->percentage, 'evaluation_grade' => $row->grade_label,
            'status' => __('reports_center.evaluation_'.$row->status),
            'view_item' => $this->items->link('admin.evaluations.approvals.show', $row->id),
        ])->all() : [];

        return $this->result($rows, $columns, $filters, ['title' => __('reports_center.teacher_evaluations'), 'subtitle' => $teacher?->name]);
    }
}
