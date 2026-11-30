<?php

namespace App\Modules\ReportsCenter\Reports\Teachers;

use App\Modules\ReportsCenter\Reports\Contracts\PickerReport;
use App\Modules\ReportsCenter\Repositories\Contracts\TeacherReportRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\TeacherItems;
use App\Modules\ReportsCenter\Support\TeacherMetrics;
use App\Modules\ReportsCenter\Support\TeacherReport;

final class WeeklyReport extends TeacherReport implements PickerReport
{
    public function __construct(
        private TeacherReportRepository $teachers,
        private TeacherMetrics $metrics,
        private TeacherItems $items,
    ) {}

    public function filters(): array
    {
        return ['date' => ['kind' => 'date', 'period' => 'weekly']]
            + $this->placementFilters() + ['teacher_picker' => ['kind' => 'picker', 'label' => 'show_teachers']]
            + $this->searchFilters();
    }

    public function columns(ReportFilters $filters): array
    {
        return $this->weeklyColumns(false);
    }

    public function rows(ReportFilters $filters): array
    {
        $columns = $this->columns($filters);
        $rows = $this->metrics->collect($filters, $this->teachers->teachers($filters), weekly: true);

        return $this->result($rows, $columns, $filters, [
            'line' => __('reports_center.week_line', ['from' => $filters->from, 'to' => $filters->to]),
        ], $this->totals($rows, $columns), [__('reports_center.weekly_target_note')]);
    }

    public function picker(ReportFilters $filters): array
    {
        $rows = $this->teachers->teachers($filters)->map(fn ($teacher) => [
            '_id' => $teacher->id, '_select_id' => $teacher->id,
            ...$teacher->only(['name', 'national_id', 'username', 'employee_id', 'phone', 'email']),
        ])->all();

        return $this->result($rows, $this->makeColumns(['name', 'national_id', 'username', 'employee_id', 'phone', 'email']), $filters, [
            'page_size' => 10, 'selectable' => true, 'title' => __('reports_center.teacher_picker_title'),
        ]);
    }

    public function drills(): array
    {
        $drills = ['teacher' => $this->teacher(...)];
        foreach (['assignments', 'videos', 'attachments'] as $kind) {
            $drills[$kind] = fn ($filters, $params) => $this->items->listing($kind, $filters, $params, ['weekly' => true]);
        }

        return $drills;
    }

    private function teacher(ReportFilters $filters, array $params): array
    {
        $columns = $this->weeklyColumns(true);
        $teacher = $this->items->findTeacher($filters, $params);
        $title = __('reports_center.catalog.teachers.weekly.0');
        if (! $teacher) {
            return $this->result([], $columns, $filters, compact('title'));
        }

        $rows = $this->metrics->collect($filters, collect([$teacher]), weekly: true, detail: true);

        return $this->result($rows, $columns, $filters, [
            'title' => "$title · $teacher->name",
            'summary' => $this->summary($teacher, collect($rows)->where('active_subjects', '>', 0)->pluck('subject_id')->filter()->unique()->count(),
                collect($rows)->pluck('class_ids')->flatten()->unique()->count()),
            'back' => true, 'refresh' => true, 'excel' => true,
        ], $this->totals($rows, $columns), [__('reports_center.weekly_target_note')]);
    }

    private function weeklyColumns(bool $detail): array
    {
        $columns = $detail
            ? $this->makeColumns(['subject', 'grade', 'weekly_period_count' => 'number', 'class_count' => 'number'])
            : $this->teacherColumns(['teacher_name' => 'link', 'subjects', 'grades', 'class_count' => 'number',
                'weekly_period_count' => 'number', 'active_subjects' => 'number'], ['teacher_name' => 'teacher']);
        $kinds = $detail ? ['assignments', 'preps', 'plans', 'videos', 'attachments'] : ['assignments', 'preps', 'plans', 'attachments', 'videos'];
        foreach ($kinds as $kind) {
            $linked = in_array($kind, ['assignments', 'videos', 'attachments'], true);
            $pair = $this->teacherColumns([$kind => $linked ? 'link' : 'number', $kind.'_target' => 'percent'], $linked ? [$kind => $kind] : []);
            if ($detail) {
                $pair[0]['group'] = $pair[1]['group'] = __("reports_center.$kind");
                $pair[0]['label'] = __('reports_center.item_count');
                if ($linked) {
                    array_push($pair[0]['drill_params'], 'subject_id', 'drill_section_id', 'unassigned_grade', 'unassigned_subject');
                }
            }
            array_push($columns, ...$pair);
        }

        return $columns;
    }
}
