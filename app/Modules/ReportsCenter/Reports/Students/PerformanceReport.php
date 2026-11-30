<?php

namespace App\Modules\ReportsCenter\Reports\Students;

use App\Models\User;
use App\Modules\ReportsCenter\Reports\Contracts\PickerReport;
use App\Modules\ReportsCenter\Repositories\Contracts\PerformanceReportRepository;
use App\Modules\ReportsCenter\Repositories\StudentQuery;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\StudentReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;

final class PerformanceReport extends StudentReport implements PickerReport
{
    private const INTERACTIONS = [
        'exam_interaction' => ['exam_responses', 'exams'],
        'assignment_interaction' => ['submissions', 'assignments'],
        'virtual_interaction' => ['virtual_attendance', 'virtual_classes'],
        'discussion_interaction' => ['discussion_responses', 'discussions'],
    ];

    public function __construct(private PerformanceReportRepository $performance, private StudentQuery $students) {}

    public function filters(): array
    {
        return parent::filters() + ['student_picker' => ['kind' => 'picker', 'label' => 'show_students']];
    }

    public function rules(): array
    {
        return parent::rules() + [
            'student_ids' => 'sometimes|array|max:'.ReportFilters::LIMIT,
            'student_ids.*' => 'integer|min:1',
        ];
    }

    public function columns(ReportFilters $filters): array
    {
        $columns = $this->makeColumns([
            'student_name' => 'link', 'national_id', 'grade', 'active_subjects' => 'number',
            'exams' => 'number', 'exam_interaction' => 'percent', 'assignments' => 'number', 'submissions' => 'number',
            'interactive_contents' => 'number', 'content_interaction' => 'percent', 'virtual_classes' => 'number',
            'virtual_interaction' => 'percent', 'average_interaction' => 'percent', 'discussions' => 'number',
            'discussion_interaction' => 'percent', 'student_login_rate' => 'percent', 'last_login' => 'datetime',
        ]);
        $columns[0] = $this->drillColumn($columns[0], 'subjects', 'student_id');

        return $columns;
    }

    public function rows(ReportFilters $filters): array
    {
        $students = $this->performance->students($filters);
        $metrics = $this->performance->subjectMetrics($filters, $students);
        $loginDays = $this->performance->loginDays($filters, $students);
        $schoolDays = array_map($this->schoolDays(...), $filters->schoolRanges);

        $rows = $students->map(function (User $student) use ($metrics, $loginDays, $schoolDays) {
            $subjects = $metrics[$student->id] ?? [];
            $subjectsWithContent = 0;
            $totals = [];
            foreach ($subjects as $subjectId => $subject) {
                if ($subjectId !== 'unassigned' && ($subject['exams'] ?? 0) + ($subject['assignments'] ?? 0)
                    + ($subject['virtual_classes'] ?? 0) + ($subject['contents'] ?? 0) > 0) {
                    $subjectsWithContent++;
                }
                foreach ($subject as $field => $value) {
                    if ($field !== 'subject') {
                        $totals[$field] = ($totals[$field] ?? 0) + (int) $value;
                    }
                }
            }

            $interactions = $this->interactions($totals);
            $available = array_filter($interactions, fn ($rate) => $rate !== null);

            return [
                '_id' => $student->id,
                'student_id' => $student->id,
                'student_name' => $student->name,
                'national_id' => $student->national_id,
                'grade' => $this->students->placement($student)['grade'],
                'active_subjects' => $subjectsWithContent,
                'exams' => $totals['exams'] ?? 0,
                'exam_interaction' => $interactions['exam_interaction'] ?? 0,
                'assignments' => $totals['assignments'] ?? 0,
                'submissions' => $totals['submissions'] ?? 0,
                'interactive_contents' => $totals['contents'] ?? 0,
                'content_interaction' => null,
                'virtual_classes' => $totals['virtual_classes'] ?? 0,
                'virtual_interaction' => $interactions['virtual_interaction'] ?? 0,
                'average_interaction' => $available === [] ? 0 : round(array_sum($available) / count($available), 2),
                'discussions' => $totals['discussions'] ?? 0,
                'discussion_interaction' => $interactions['discussion_interaction'] ?? 0,
                'student_login_rate' => $this->percentage((int) ($loginDays[$student->id] ?? 0), $schoolDays[$student->school_id]) ?? 0,
                'last_login' => $student->last_login_at?->toDateTimeString(),
            ];
        })->all();

        return $this->result($rows, $this->columns($filters), $filters, notes: [__('reports_center.performance_note'), __('reports_center.performance_tracking_gap')]);
    }

    public function picker(ReportFilters $filters): array
    {
        $rows = $this->performance->students($filters, picker: true)->map(fn (User $student) => [
            '_id' => $student->id,
            '_select_id' => $student->id,
            'name' => $student->name,
            'national_id' => $student->national_id,
            'academic_id' => $student->academic_id,
            'gender' => $student->gender ? __("reports_center.gender_{$student->gender}") : null,
        ] + $this->students->placement($student))->all();

        return $this->result($rows, $this->makeColumns(['name', 'national_id', 'academic_id', 'grade', 'class', 'gender']), $filters, [
            'page_size' => 10,
            'selectable' => true,
        ]);
    }

    public function drills(): array
    {
        return ['subjects' => $this->subjects(...)];
    }

    private function subjects(ReportFilters $filters, array $parameters): array
    {
        $id = (int) Validator::make($parameters, ['student_id' => 'required|integer|min:1'])->validate()['student_id'];
        $students = $this->performance->students($filters, $id);
        $student = $students->first();
        $columns = $this->makeColumns(['subject']);
        foreach ([
            'exams' => 'exam_interaction', 'assignments' => 'assignment_interaction', 'virtual_classes' => 'virtual_interaction',
            'discussions' => 'discussion_interaction', 'attachments' => 'attachment_interaction',
        ] as $count => $rate) {
            $label = __("reports_center.$count");
            $group = $this->makeColumns([$count => 'number', $rate => 'percent']);
            $group[0]['label'] = __('reports_center.performance_subject_count', ['subject' => $label]);
            $group[1]['label'] = __('reports_center.performance_subject_rate', ['subject' => $label]);
            array_push($columns, ...$group);
        }
        if ($student === null) {
            return $this->result([], $columns, $filters, ['title' => __('reports_center.subjects_title')]);
        }

        $metrics = $this->performance->subjectMetrics($filters, $students)[$id] ?? [];
        $rows = collect($metrics)->except('unassigned')->sortBy('subject')->map(function (array $subject, int $id) {
            $rates = $this->interactions($subject);

            return [
                '_id' => $id,
                'subject' => $subject['subject'],
                'exams' => (int) ($subject['exams'] ?? 0),
                'exam_interaction' => $rates['exam_interaction'] ?? 0,
                'assignments' => (int) ($subject['assignments'] ?? 0),
                'assignment_interaction' => $rates['assignment_interaction'] ?? 0,
                'virtual_classes' => (int) ($subject['virtual_classes'] ?? 0),
                'virtual_interaction' => $rates['virtual_interaction'] ?? 0,
                'discussions' => (int) ($subject['discussions'] ?? 0),
                'discussion_interaction' => $rates['discussion_interaction'] ?? 0,
                'attachments' => (int) ($subject['attachments'] ?? 0),
                'attachment_interaction' => null,
            ];
        })->values()->all();

        return $this->result($rows, $columns, $filters, [
            'title' => __('reports_center.student_subjects_title', ['name' => $student->name]),
            'subtitle' => implode(' - ', array_filter($this->students->placement($student))),
            'back' => true,
            'summary' => [
                ['label' => __('reports_center.school'), 'value' => $student->school_name],
                ['label' => __('reports_center.student_name'), 'value' => $student->name],
                ['label' => __('reports_center.interactive_contents'), 'value' => array_sum(array_column($metrics, 'contents'))],
            ],
        ], notes: [__('reports_center.performance_note'), __('reports_center.performance_tracking_gap')]);
    }

    private function interactions(array $counts): array
    {
        $values = [];
        foreach (self::INTERACTIONS as $key => [$completed, $total]) {
            $values[$key] = $this->percentage((int) ($counts[$completed] ?? 0), (int) ($counts[$total] ?? 0));
        }

        return $values;
    }

    private function percentage(int $count, int $total): ?float
    {
        return $total > 0 ? round(100 * $count / $total, 2) : null;
    }

    private function schoolDays(array $range): int
    {
        [$from, $to] = array_map(fn (string $date) => CarbonImmutable::parse($date), $range);
        $days = (int) $from->diffInDays($to) + 1;
        $count = intdiv($days, 7) * 5;
        for ($offset = 0; $offset < $days % 7; $offset++) {
            $count += ($from->dayOfWeek + $offset) % 7 < 5 ? 1 : 0;
        }

        return $count;
    }
}
