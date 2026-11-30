<?php

namespace App\Modules\ReportsCenter\Support;

use App\Models\User;
use App\Modules\ReportsCenter\Repositories\Contracts\TeacherActivityRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\TeacherReportRepository;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class TeacherItems extends ReportDefinition
{
    public const KINDS = ['exams', 'assignments', 'videos', 'attachments', 'virtual-classes', 'discussions', 'preps'];

    public function __construct(private TeacherReportRepository $teachers, private TeacherActivityRepository $activity) {}

    public function findTeacher(ReportFilters $filters, array $params): ?User
    {
        $id = (int) Validator::make($params, ['teacher_id' => 'required|integer|min:1'])->validate()['teacher_id'];

        return $this->teachers->teachers($filters, $id)->first();
    }

    public function listing(string $kind, ReportFilters $filters, array $params, array $options = []): array
    {
        $teacher = $this->findTeacher($filters, $params);
        $fields = match ($kind) {
            'exams' => ['subject', 'grade', 'teacher_name', 'item_title', 'questions' => 'number', 'score',
                'published_at' => 'datetime', 'updated_at' => 'datetime', 'due_at' => 'datetime', 'late_submission',
                'last_preview', 'remarks', 'view_item' => 'button', 'submitted' => 'number', 'not_submitted' => 'number'],
            'assignments' => ['subject', 'grade', 'teacher_name', 'item_title', 'questions' => 'number', 'score',
                'created_at' => 'datetime', 'published_at' => 'datetime', 'updated_at' => 'datetime', 'due_at' => 'date',
                'late_submission', 'last_preview', 'remarks', 'view_item' => 'button', 'submitted' => 'number', 'not_submitted' => 'number'],
            'videos', 'attachments' => ['subjects', 'grades', 'teacher_name', 'item_title', 'description', 'likes' => 'number',
                'last_preview', 'remarks', 'view_item' => 'button', 'updated_at' => 'datetime', 'published_at' => 'datetime'],
            'virtual-classes' => ['teacher_name', 'subject', 'classes', 'item_title', 'starts_at' => 'datetime', 'duration',
                'platform', 'teacher_started' => 'datetime', 'view_attendance' => 'button', 'attendees' => 'number'],
            'discussions' => ['item_title', 'subject', 'classes', 'topics' => 'number', 'comments' => 'number', 'last_activity' => 'datetime'],
            'preps' => ['subjects', 'grades', 'teacher_name', 'item_title', 'created_at' => 'datetime', 'published_at' => 'datetime',
                'last_preview', 'remarks', 'view_item' => 'button', 'updated_at' => 'datetime', 'publish_count' => 'number'],
        };
        $columns = $this->makeColumns($fields);
        $title = __('reports_center.items_'.str_replace('-', '_', $kind));
        if ($teacher === null) {
            return $this->result([], $columns, $filters, compact('title'));
        }

        $options += Validator::make($params, [
            'subject_id' => 'nullable|integer|min:1', 'drill_section_id' => 'nullable|integer|min:1',
            'unassigned_grade' => 'nullable|boolean', 'unassigned_subject' => 'nullable|boolean',
        ])->validate();
        if ($kind === 'virtual-classes') {
            $options += Validator::make($params, [
                'drill_title' => 'nullable|string|max:255', 'drill_status' => 'nullable|in:scheduled,completed,cancelled',
            ])->validate();
            $options += ['title' => $options['drill_title'] ?? null, 'status' => $options['drill_status'] ?? null];
        }
        $rows = $this->activity->items($filters, collect([$teacher]), $kind, $options);
        $classes = in_array($kind, ['virtual-classes', 'discussions'], true) ? $this->activity->classLabels($filters) : collect();
        $rows = $rows->map(function ($item) use ($kind, $classes, $teacher) {
            $decoded = json_decode($item->class_ids ?? 'null', true);
            $classIds = is_array($decoded) ? $decoded : [];
            $fallback = $kind === 'discussions' && $item->scope_type === 'class' ? $item->scope_id : ($item->class_id ?? null);
            if ($fallback) {
                $classIds[] = $fallback;
            }
            $labels = collect($classIds)->unique()->map(fn ($id) => $classes->get($id))->filter()
                ->where('school_id', $teacher->school_id)->map(fn ($class) => $class->grade.' - '.$class->name.($class->division ? ' - '.$class->division : ''));
            $base = ['_id' => $item->id, 'teacher_name' => $item->teacher_name, 'subject' => $item->subject,
                'grade' => $item->grade, 'item_title' => $item->title ?? null, 'updated_at' => $item->updated_at];

            $specific = match ($kind) {
                'exams', 'assignments' => [
                    'questions' => isset($item->questions) ? (int) $item->questions : null,
                    'score' => (float) ($item->total_marks ?? $item->max_score),
                    'created_at' => $item->created_at,
                    'published_at' => $kind === 'exams' ? $item->start_time : ($item->status === 'published' ? $item->created_at : null),
                    'due_at' => $item->end_time ?? $item->due_date ?? null,
                    'late_submission' => isset($item->allow_late_submission) ? __('reports_center.'.($item->allow_late_submission ? 'yes' : 'no')) : null,
                    'last_preview' => null, 'remarks' => $item->description,
                    'view_item' => $this->link($kind === 'exams' ? 'admin.exams.show' : 'admin.assignments.show', $item->id),
                    'submitted' => (int) $item->responses, 'not_submitted' => max(0, $item->targets - $item->responses),
                ],
                'videos', 'attachments' => [
                    'subjects' => $item->subject, 'grades' => null, 'description' => $item->description, 'likes' => null,
                    'last_preview' => null, 'remarks' => null, 'view_item' => $this->contentLink($item),
                    'published_at' => null,
                ],
                'virtual-classes' => [
                    'classes' => $labels->implode('، ') ?: null, 'starts_at' => $item->scheduled_at,
                    'duration' => $item->duration_minutes, 'platform' => $item->platform, 'teacher_started' => $item->started_at,
                    'view_attendance' => $this->link('manage.virtual-classes.show', $item->id), 'attendees' => (int) $item->responses,
                ],
                'discussions' => [
                    'classes' => $labels->implode('، ') ?: null, 'topics' => (int) $item->topics_count,
                    'comments' => (int) $item->comments_count, 'last_activity' => $item->last_activity_at,
                ],
                'preps' => [
                    'subjects' => $item->subject, 'grades' => $item->grade,
                    'item_title' => $item->lesson_title ?: ($item->topics ? Str::limit($item->topics, 100) : null),
                    'created_at' => $item->created_at, 'published_at' => $item->prepared_at, 'last_preview' => null,
                    'remarks' => $item->notes, 'view_item' => $this->link('admin.weekly-plans.show', $item->id), 'publish_count' => null,
                ],
            };

            return $specific + $base;
        })->all();

        return $this->result($rows, $columns, $filters, [
            'title' => ($options['weekly'] ?? false) ? "$title · $teacher->name" : $title,
            'subtitle' => $teacher->school.' · '.__('reports_center.period_line', ['from' => $filters->schoolRanges[$teacher->school_id][0],
                'to' => $filters->schoolRanges[$teacher->school_id][1]]),
            'breadcrumb' => [$teacher->name, $title],
            'back' => $options['weekly'] ?? false,
            'excel' => $options['weekly'] ?? false,
            'refresh' => $options['weekly'] ?? false,
            'virtual_filter' => $kind === 'virtual-classes',
        ], notes: in_array($kind, ['videos', 'attachments'], true) ? [__('reports_center.content_publish_gap')] : []);
    }

    public function link(string $route, int|array $parameters): ?array
    {
        return Route::has($route) ? ['url' => route($route, $parameters), 'label' => __('reports_center.view_item')] : null;
    }

    private function contentLink(object $item): ?array
    {
        if ($item->file_path && Route::has('manage.subject-contents.download')) {
            return $this->link('manage.subject-contents.download', [$item->subject_id, $item->id]);
        }

        return $item->url && in_array(strtolower((string) parse_url($item->url, PHP_URL_SCHEME)), ['http', 'https'], true)
            ? ['url' => $item->url, 'label' => __('reports_center.view_item')] : null;
    }
}
