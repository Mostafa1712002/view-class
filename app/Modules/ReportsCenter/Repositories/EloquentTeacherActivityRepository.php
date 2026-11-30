<?php

namespace App\Modules\ReportsCenter\Repositories;

use App\Modules\ReportsCenter\Repositories\Contracts\TeacherActivityRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class EloquentTeacherActivityRepository implements TeacherActivityRepository
{
    public function __construct(private TeacherQuery $teachers, private StudentQuery $students, private LoginActivityQuery $logins) {}

    public function metrics(ReportFilters $filters, Collection $teachers, array $kinds, bool $interactions = false): array
    {
        $metrics = [];
        foreach ($kinds as $kind) {
            $fields = ['owner.id as teacher_id', 'item.subject_id', 'subject.name as subject', 'section.id as section_id', 'section.name as grade'];
            $perItem = $this->source($filters, $teachers, $kind, $kind === 'preps' ? ['prepared' => 1] : [])->select($fields);
            $withInteractions = $interactions && in_array($kind, ['exams', 'assignments', 'virtual-classes'], true);
            if ($withInteractions) {
                [$submitted, $targets] = $this->participation($filters, $kind);
                $perItem->selectSub($submitted, 'responses')->selectSub($targets, 'targets');
            }
            // Per-item subqueries are summed OUTSIDE the derived table: MariaDB (rawani) rejects
            // SUM((subquery containing a nested subquery)) in a grouped query with error 1140.
            $query = DB::query()->fromSub($perItem, 'per_item')
                ->select('teacher_id', 'subject_id', 'subject', 'section_id', 'grade')
                ->selectRaw('COUNT(*) as item_count');
            if ($withInteractions) {
                $query->selectRaw('SUM(responses) as responses, SUM(targets) as targets');
            }
            $metrics[$kind] = $query->groupBy('teacher_id', 'subject_id', 'subject', 'section_id', 'grade')
                ->get()->groupBy('teacher_id');
        }

        return $metrics;
    }

    public function items(ReportFilters $filters, Collection $teachers, string $kind, array $options = []): Collection
    {
        $query = $this->source($filters, $teachers, $kind, $options)
            ->select('item.*', 'owner.name as teacher_name', 'subject.name as subject', 'section.name as grade',
                'classroom.name as class_name', 'classroom.division');
        if (in_array($kind, ['exams', 'assignments', 'virtual-classes'], true)) {
            [$submitted, $targets] = $this->participation($filters, $kind);
            $query->selectSub($submitted, 'responses')->selectSub($targets, 'targets');
        }
        if ($kind === 'exams') {
            $query->selectSub(DB::table('exam_questions')->whereColumn('exam_id', 'item.id')->selectRaw('COUNT(*)'), 'questions');
        }

        return $query->orderByDesc('item.id')->limit(ReportFilters::LIMIT)->get();
    }

    public function plans(ReportFilters $filters, Collection $teachers): Collection
    {
        return $this->source($filters, $teachers, 'preps')->where('item.is_prepared', true)
            ->orderByDesc('item.week_start_date')->orderByDesc('item.id')->get('item.*');
    }

    public function prepMetrics(ReportFilters $filters, Collection $teachers): Collection
    {
        return $this->source($filters, $teachers, 'preps')
            ->select('owner.id as teacher_id', 'item.subject_id', 'subject.name as subject', 'section.id as section_id', 'section.name as grade')
            ->selectRaw('COUNT(*) as item_count')->groupBy('owner.id', 'item.subject_id', 'subject.name', 'section.id', 'section.name')
            ->get()->groupBy('teacher_id');
    }

    public function prepTotals(ReportFilters $filters, Collection $teachers): Collection
    {
        $length = DB::connection()->getDriverName() === 'sqlite' ? 'json_array_length' : 'JSON_LENGTH';

        return $this->source($filters, $teachers, 'preps')
            ->select('owner.id as teacher_id')->selectRaw('COUNT(*) as added, SUM(item.is_prepared) as published')
            ->selectRaw("SUM(CASE WHEN $length(item.attachments) > 0 THEN 1 ELSE 0 END) as linked")
            ->groupBy('owner.id')->get()->keyBy('teacher_id');
    }

    public function classStudents(ReportFilters $filters, Collection $classes): Collection
    {
        return $this->memberships($filters)->whereIntegerInRaw('member.class_id', $classes->all())
            ->leftJoinSub($this->logins->loggedUsers($filters), 'logged', fn ($join) => $join
                ->on('logged.school_id', '=', 'member.school_id')->on('logged.user_id', '=', 'member.student_id'))
            ->get(['member.class_id', 'member.student_id', 'logged.user_id as logged_in'])->groupBy('class_id');
    }

    public function virtualTotals(ReportFilters $filters, Collection $teachers): Collection
    {
        [$attendees] = $this->participation($filters, 'virtual-classes');

        return $this->source($filters, $teachers, 'virtual-classes', ['host' => true])
            ->select('owner.id as teacher_id')->selectRaw('COUNT(*) as scheduled, MAX(item.scheduled_at) as last_class')
            ->selectRaw("SUM(CASE WHEN item.started_at IS NOT NULL OR item.status = 'completed' THEN 1 ELSE 0 END) as executed")
            ->selectRaw('SUM(('.$attendees->toSql().')) as attendees', $attendees->getBindings())
            ->groupBy('owner.id')->get()->keyBy('teacher_id');
    }

    public function classLabels(ReportFilters $filters): Collection
    {
        return DB::table('classes as classroom')->join('sections as section', 'section.id', '=', 'classroom.section_id')
            ->whereIntegerInRaw('section.school_id', array_keys($filters->schoolRanges))
            ->get(['classroom.id', 'classroom.name', 'classroom.division', 'section.school_id', 'section.name as grade'])->keyBy('id');
    }

    private function source(ReportFilters $filters, Collection $teachers, string $kind, array $options = []): Builder
    {
        [$table, $owner, $school, $class, $deleted] = match ($kind) {
            'exams' => ['exams', 'teacher_id', false, 'item.class_id', false],
            'assignments' => ['assignments', 'teacher_id', true, 'item.class_id', false],
            'videos', 'attachments' => ['subject_contents', 'teacher_id', true, 'NULL', true],
            'virtual-classes' => ['virtual_classes', ($options['host'] ?? false) ? 'teacher_id' : 'created_by', true, 'item.class_id', true],
            'discussions' => ['discussion_rooms', 'created_by', true, "CASE WHEN item.scope_type = 'class' THEN item.scope_id END", true],
            'preps' => ['weekly_plans', 'teacher_id', false, 'item.class_id', false],
        };
        $query = DB::table("$table as item")->joinSub(
            $this->teachers->query($filters)->whereIntegerInRaw('users.id', $teachers->pluck('id')->all())
                ->select('users.id', 'users.name', 'users.school_id'), 'owner', "item.$owner", '=', 'owner.id',
        )->leftJoin('classes as classroom', 'classroom.id', '=', DB::raw($class))
            ->leftJoin('sections as section', 'section.id', '=', 'classroom.section_id')
            ->leftJoin('subjects as subject', fn ($join) => $join->on('subject.id', '=', 'item.subject_id')
                ->where(fn ($q) => $q->whereColumn('subject.school_id', 'owner.school_id')->orWhereNull('subject.school_id')))
            ->where(fn ($q) => $q->whereNull(DB::raw($class))->orWhereColumn('section.school_id', 'owner.school_id'))
            ->where(fn ($q) => $q->whereNull('item.subject_id')->orWhereNotNull('subject.id'));
        if ($school) {
            $query->where(fn ($q) => $q->whereColumn('item.school_id', 'owner.school_id')->orWhereNull('item.school_id'));
        }
        if ($deleted) {
            $query->whereNull('item.deleted_at');
        }
        if ($kind === 'preps') {
            $query->where(function (Builder $q) use ($filters) {
                foreach ($filters->schoolRanges as $id => [$from, $to]) {
                    $q->orWhere(fn ($range) => $range->where('owner.school_id', $id)
                        ->where('item.week_start_date', '<=', $to)->where('item.week_end_date', '>=', $from));
                }
            });
            if (isset($options['prepared'])) {
                $query->where('item.is_prepared', $options['prepared']);
            }
        } else {
            $this->students->constrainDates($query, $filters, 'owner.school_id',
                $kind === 'virtual-classes' ? 'item.scheduled_at' : 'item.created_at', true);
        }
        if (in_array($kind, ['videos', 'attachments'], true)) {
            $query->where('item.type', $kind === 'videos' ? 'video' : 'attachment');
        }
        foreach (['section_id' => 'section.id', 'class_id' => 'classroom.id'] as $filter => $column) {
            if ($id = $filters->get($filter)) {
                if (in_array($kind, ['exams', 'assignments', 'preps'], true)) {
                    $query->where($column, $id);
                } else {
                    $query->where(fn ($q) => $q->where($column, $id)
                        ->orWhere(fn ($unassigned) => $unassigned->whereNull('classroom.id')
                            ->where(fn ($match) => $match->whereNull('item.subject_id')
                                ->orWhereExists($this->teachers->schedule($filters)->selectRaw('1')
                                    ->whereColumn('section.school_id', 'owner.school_id')
                                    ->whereColumn('slot.subject_id', 'item.subject_id')
                                    ->whereRaw('COALESCE(slot.substitute_teacher_id, slot.teacher_id) = owner.id')))));
                }
            }
        }
        if (isset($options['subject_id'])) {
            $query->where('item.subject_id', $options['subject_id']);
        } elseif ($options['unassigned_subject'] ?? false) {
            $query->whereNull('item.subject_id');
        }
        if (isset($options['drill_section_id'])) {
            $query->where(fn ($q) => $q->where('section.id', $options['drill_section_id'])->orWhereNull('section.id'));
        } elseif ($options['unassigned_grade'] ?? false) {
            $query->whereNull('section.id');
        }
        if (! empty($options['title'])) {
            $query->whereLike('item.title', '%'.$options['title'].'%');
        }
        if (! empty($options['status'])) {
            $query->where('item.status', $options['status']);
        }

        return $query;
    }

    private function memberships(ReportFilters $filters): Builder
    {
        $students = $this->students->query(new ReportFilters([], $filters->schoolRanges, $filters->from, $filters->to, []))
            ->select('users.id as student_id', 'users.school_id');
        $home = (clone $students)->whereNotNull('users.class_room_id')->addSelect('users.class_room_id as class_id');
        $enrolled = $students->join('class_student as roster', 'roster.student_id', '=', 'users.id')->addSelect('roster.class_id');

        return DB::query()->fromSub($home->union($enrolled), 'member')
            ->join('classes as member_class', 'member_class.id', '=', 'member.class_id')
            ->join('sections as member_section', fn ($join) => $join->on('member_section.id', '=', 'member_class.section_id')
                ->on('member_section.school_id', '=', 'member.school_id'));
    }

    private function participation(ReportFilters $filters, string $kind): array
    {
        if ($kind !== 'virtual-classes') {
            $members = $this->memberships($filters)->whereColumn('member.class_id', 'item.class_id')
                ->whereColumn('member.school_id', 'owner.school_id');
            [$table, $id] = $kind === 'exams' ? ['student_exams', 'exam_id'] : ['assignment_submissions', 'assignment_id'];
            $submitted = (clone $members)->join("$table as response", 'response.student_id', '=', 'member.student_id')
                ->whereColumn("response.$id", 'item.id')
                ->when($kind === 'exams', fn ($q) => $q->whereIn('response.status', ['submitted', 'graded']),
                    fn ($q) => $q->whereNotNull('response.submitted_at'))
                ->selectRaw('COUNT(DISTINCT member.student_id)');

            return [$submitted, $members->selectRaw('COUNT(DISTINCT member.student_id)')];
        }

        $attendees = DB::table('virtual_class_attendees as attendee')->join('users as student', 'student.id', '=', 'attendee.student_id')
            ->whereColumn('student.school_id', 'owner.school_id')->whereNull('student.deleted_at')
            ->where(fn ($q) => $q->whereColumn('attendee.school_id', 'owner.school_id')->orWhereNull('attendee.school_id'))
            ->whereColumn('attendee.virtual_class_id', 'item.id')->selectRaw('COUNT(DISTINCT attendee.student_id)');
        $targets = $this->students->query(new ReportFilters([], $filters->schoolRanges, $filters->from, $filters->to, []))
            ->whereColumn('users.school_id', 'owner.school_id')->selectRaw('COUNT(*)');
        $target = fn (Builder $q, string $kind) => $q->selectRaw('1')->from('virtual_class_targets as target')
            ->whereColumn('target.virtual_class_id', 'item.id')->where('target.kind', $kind);
        $member = $this->memberships($filters)->selectRaw('1')->whereColumn('member.student_id', 'users.id');
        $targets->where(fn ($q) => $q
            ->where(fn ($all) => $all->where('item.target_type', 'all')->where(fn ($legacy) => $legacy
                ->whereNull('item.class_id')->orWhereExists((clone $member)->whereColumn('member.class_id', 'item.class_id'))))
            ->orWhereExists(fn ($q) => $target($q, 'user')->whereColumn('target.target_id', 'users.id'))
            ->orWhere(fn ($q) => $q->where('item.target_type', 'specific_roles')->whereExists(fn ($role) => $target($role, 'role')
                ->join('role_user as user_role', 'user_role.role_id', '=', 'target.target_id')->whereColumn('user_role.user_id', 'users.id')))
            ->orWhere(fn ($q) => $q->where('item.target_type', 'job_titles')
                ->whereExists(fn ($job) => $target($job, 'job_title')->whereColumn('target.target_id', 'users.job_title_id')))
            ->orWhere(fn ($q) => $q->where('item.target_type', 'students')->where(fn ($scope) => $scope
                ->where(fn ($all) => $all->whereNull('item.class_ids')->whereNull('item.grade_levels'))
                ->orWhereExists((clone $member)->whereRaw($this->jsonMember('item.class_ids', 'member.class_id')
                    .' OR '.$this->jsonMember('item.grade_levels', 'member_class.grade_level'))))));

        return [$attendees, $targets->toBase()];
    }

    private function jsonMember(string $json, string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "EXISTS (SELECT 1 FROM json_each($json) WHERE CAST(value AS INTEGER) = $column)"
            : "(JSON_CONTAINS($json, CAST($column AS CHAR)) OR JSON_CONTAINS($json, JSON_QUOTE(CAST($column AS CHAR))))";
    }
}
