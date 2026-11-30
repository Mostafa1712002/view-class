<?php

namespace App\Modules\ReportsCenter\Reports\Teachers;

use App\Modules\ReportsCenter\Repositories\Contracts\TeacherReportRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\TeacherItems;
use App\Modules\ReportsCenter\Support\TeacherMetrics;
use App\Modules\ReportsCenter\Support\TeacherReport;

final class PerformanceReport extends TeacherReport
{
    public function __construct(
        private TeacherReportRepository $teachers,
        private TeacherMetrics $metrics,
        private TeacherItems $items,
    ) {}

    public function filters(): array
    {
        return ['period' => ['kind' => 'period']] + $this->placementFilters() + $this->searchFilters();
    }

    public function columns(ReportFilters $filters): array
    {
        $columns = $this->teacherColumns([
            'teacher_name' => 'link', 'subjects', 'grades', 'class_count' => 'number', 'period_count' => 'number',
            'active_subjects' => 'number', 'exams' => 'link', 'exams_rate' => 'percent',
            'assignments' => 'link', 'assignments_rate' => 'percent', 'videos' => 'link', 'videos_rate' => 'percent',
            'attachments' => 'link', 'attachments_rate' => 'percent', 'virtual_classes' => 'link',
            'virtual_classes_rate' => 'percent', 'average_interaction' => 'percent', 'discussions' => 'link', 'preps' => 'link',
            'student_count' => 'number', 'student_login_rate' => 'percent', 'last_login' => 'datetime',
            'teacher_login_rate' => 'percent', 'school', 'national_id', 'username', 'phone', 'email',
        ], ['teacher_name' => 'subjects', 'exams' => 'exams', 'assignments' => 'assignments', 'videos' => 'videos',
            'attachments' => 'attachments', 'virtual_classes' => 'virtual-classes', 'discussions' => 'discussions', 'preps' => 'preps']);

        foreach ($columns as &$column) {
            if (in_array($column['key'], ['school', 'national_id', 'username', 'phone', 'email'], true)) {
                $column['default_visible'] = false;
            }
        }

        return $columns;
    }

    public function rows(ReportFilters $filters): array
    {
        $rows = $this->metrics->collect($filters, $this->teachers->teachers($filters), weekly: false);
        $columns = $this->columns($filters);

        return $this->result($rows, $columns, $filters, [
            'print_label' => 'print_report',
            'line' => __('reports_center.teacher_count', ['count' => count($rows)]).' · '.
                __('reports_center.period_line', ['from' => $filters->from, 'to' => $filters->to]),
        ], $this->totals($rows, $columns), $this->notes());
    }

    public function drills(): array
    {
        $drills = ['subjects' => $this->subjects(...)];
        foreach (TeacherItems::KINDS as $kind) {
            $drills[$kind] = fn ($filters, $params) => $this->items->listing(
                $kind, $filters, $params, $kind === 'preps' ? ['prepared' => 1] : [],
            );
        }

        return $drills;
    }

    private function subjects(ReportFilters $filters, array $params): array
    {
        $columns = $this->makeColumns(['subject', 'grade']);
        foreach (['exams', 'assignments', 'preps', 'virtual_classes', 'videos', 'attachments'] as $kind) {
            $pair = $this->teacherColumns([$kind => 'link', $kind.'_rate' => 'percent'], [$kind => str_replace('_', '-', $kind)]);
            $pair[0]['group'] = $pair[1]['group'] = __("reports_center.$kind");
            $pair[0]['label'] = __('reports_center.item_count');
            $pair[1]['label'] = __('reports_center.student_interaction');
            foreach (['subject_id', 'drill_section_id', 'unassigned_grade', 'unassigned_subject'] as $param) {
                $pair[0]['drill_params'][] = $param;
            }
            array_push($columns, ...$pair);
        }
        array_push($columns, ...$this->teacherColumns([
            'class_count' => 'number', 'period_count' => 'number', 'discussions' => 'link', 'student_count' => 'number',
            'student_login_rate' => 'percent', 'teacher_login_rate' => 'percent',
        ], ['discussions' => 'discussions']));
        $lastDrill = count($columns) - 4;
        array_push($columns[$lastDrill]['drill_params'], 'subject_id', 'drill_section_id', 'unassigned_grade', 'unassigned_subject');
        $title = __('reports_center.teacher_subjects_title');
        $teacher = $this->items->findTeacher($filters, $params);
        if (! $teacher) {
            return $this->result([], $columns, $filters, compact('title'));
        }
        $teachers = collect([$teacher]);
        $rows = $this->metrics->collect($filters, $teachers, weekly: false, detail: true);
        $classes = collect($rows)->pluck('class_ids')->flatten()->unique()->count();
        $subjects = collect($rows)->where('active_subjects', '>', 0)->pluck('subject_id')->filter()->unique()->count();

        return $this->result($rows, $columns, $filters, [
            'title' => $title,
            'subtitle' => $teacher->school.' · '.__('reports_center.period_line', ['from' => $filters->from, 'to' => $filters->to]),
            'breadcrumb' => [$teacher->name, $title],
            'summary' => $this->summary($teacher, $subjects, $classes),
        ], $this->totals($rows, $columns), $this->notes());
    }

    private function notes(): array
    {
        return [__('reports_center.teacher_performance_note'), __('reports_center.teacher_tracking_gap')];
    }
}
