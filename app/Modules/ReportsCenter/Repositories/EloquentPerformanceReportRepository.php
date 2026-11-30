<?php

namespace App\Modules\ReportsCenter\Repositories;

use App\Modules\ReportsCenter\Repositories\Contracts\PerformanceReportRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class EloquentPerformanceReportRepository implements PerformanceReportRepository
{
    public function __construct(private StudentQuery $students, private LoginActivityQuery $logins) {}

    public function students(ReportFilters $filters, ?int $studentId = null, bool $picker = false): Collection
    {
        $query = $this->students->query($filters)->select([
            'users.id', 'users.name', 'users.school_id', 'users.section_id', 'users.class_room_id',
            'users.national_id', 'users.last_login_at', 'users.gender',
        ])->orderBy('users.name')->orderBy('users.id');

        if ($studentId !== null) {
            $query->whereKey($studentId)->join('schools as school', 'school.id', '=', 'users.school_id')
                ->addSelect(DB::raw("COALESCE(NULLIF(school.name_ar, ''), school.name) as school_name"));
        }
        if ($picker) {
            $query->leftJoin('student_profiles as profile', 'profile.user_id', '=', 'users.id')
                ->addSelect('profile.academic_id');
        } elseif ($filters->get('student_ids', []) !== []) {
            $query->whereIntegerInRaw('users.id', $filters->get('student_ids'));
        }

        return $this->students->withPlacement($query, $filters)->limit(ReportFilters::LIMIT)->get();
    }

    public function subjectMetrics(ReportFilters $filters, Collection $students): array
    {
        if ($students->isEmpty()) {
            return [];
        }

        $studentIds = $students->pluck('id')->all();
        $memberships = $this->memberships($filters, $studentIds);
        $audience = DB::table('users as student')->whereIntegerInRaw('student.id', $studentIds)
            ->whereNull('student.deleted_at')
            ->whereIn('student.school_id', array_keys($filters->schoolRanges));
        $metrics = [];
        foreach ([
            $this->exams($filters, $memberships),
            $this->assignments($filters, $memberships),
            $this->contents($filters, $memberships),
            $this->virtualClasses($filters, $audience, $memberships),
            $this->discussions($filters, $audience, $memberships),
        ] as $group) {
            foreach ($group as $row) {
                $values = (array) $row;
                $subjectId = $row->subject_id ?? 'unassigned';
                unset($values['student_id'], $values['subject_id']);
                $metrics[$row->student_id][$subjectId] = $values + ($metrics[$row->student_id][$subjectId] ?? []);
            }
        }

        return $metrics;
    }

    public function loginDays(ReportFilters $filters, Collection $students): Collection
    {
        return $students->isEmpty() ? collect() : $this->logins->schoolDayCounts($filters, $students->pluck('id')->all());
    }

    private function memberships(ReportFilters $filters, array $studentIds): Builder
    {
        $base = DB::table('users')
            ->whereIn('users.school_id', array_keys($filters->schoolRanges))
            ->whereIntegerInRaw('users.id', $studentIds)->whereNull('users.deleted_at')
            ->select('users.id as student_id', 'users.school_id');
        $home = (clone $base)->whereNotNull('users.class_room_id')->addSelect('users.class_room_id as class_id');
        $enrolled = (clone $base)->join('class_student as roster', 'roster.student_id', '=', 'users.id')
            ->addSelect('roster.class_id');

        return DB::query()->fromSub($home->union($enrolled), 'roster')
            ->join('classes', 'classes.id', '=', 'roster.class_id')
            ->join('sections', fn (JoinClause $join) => $join->on('sections.id', '=', 'classes.section_id')
                ->on('sections.school_id', '=', 'roster.school_id'))
            ->select('roster.student_id', 'roster.school_id', 'roster.class_id', 'classes.grade_level');
    }

    private function exams(ReportFilters $filters, Builder $memberships): Collection
    {
        $targets = fn (Builder $q) => $q->selectRaw('1')->from('exam_students as exam_target')
            ->whereColumn('exam_target.exam_id', 'item.id');
        $query = $this->classItems('exams', $memberships)
            ->where('item.is_published', true)
            ->where(fn (Builder $q) => $q->whereNotExists($targets)
                ->orWhereExists(fn (Builder $target) => $targets($target)->whereColumn('exam_target.student_id', 'member.student_id')))
            ->leftJoin('student_exams as response', fn (JoinClause $join) => $join
                ->on('response.exam_id', '=', 'item.id')->on('response.student_id', '=', 'member.student_id')
                ->whereIn('response.status', ['submitted', 'graded']))
            ->selectRaw('COUNT(DISTINCT item.id) as exams, COUNT(DISTINCT response.exam_id) as exam_responses');

        $this->students->constrainDates($query, $filters, 'member.school_id', 'item.start_time', true);

        return $query->get();
    }

    private function assignments(ReportFilters $filters, Builder $memberships): Collection
    {
        $query = $this->classItems('assignments', $memberships)
            ->where(fn (Builder $q) => $q->whereColumn('item.school_id', 'member.school_id')->orWhereNull('item.school_id'))
            ->where('item.status', 'published')
            ->leftJoin('assignment_submissions as response', fn (JoinClause $join) => $join
                ->on('response.assignment_id', '=', 'item.id')->on('response.student_id', '=', 'member.student_id')
                ->whereNotNull('response.submitted_at'))
            ->selectRaw('COUNT(DISTINCT item.id) as assignments, COUNT(DISTINCT response.assignment_id) as submissions');

        $this->students->constrainDates($query, $filters, 'member.school_id', 'item.created_at', true);

        return $query->get();
    }

    private function classItems(string $table, Builder $memberships): Builder
    {
        return DB::table("$table as item")->joinSub($memberships, 'member', 'member.class_id', '=', 'item.class_id')
            ->join('subjects as subject', fn (JoinClause $join) => $join->on('subject.id', '=', 'item.subject_id')
                ->on('subject.school_id', '=', 'member.school_id'))
            ->select('member.student_id', 'subject.id as subject_id', 'subject.name as subject')
            ->groupBy('member.student_id', 'subject.id', 'subject.name');
    }

    private function contents(ReportFilters $filters, Builder $memberships): Collection
    {
        return DB::query()->fromSub($memberships, 'member')
            ->join('subjects as subject', fn (JoinClause $join) => $join->on('subject.school_id', '=', 'member.school_id')
                ->whereRaw($this->jsonContainsColumn('subject.grade_levels', 'member.grade_level'))
                ->where('subject.is_active', true)->whereNull('subject.deleted_at'))
            ->leftJoin('subject_contents as item', function (JoinClause $join) use ($filters) {
                $join->on('item.subject_id', '=', 'subject.id')
                    ->where(fn (Builder $q) => $q->whereColumn('item.school_id', 'member.school_id')->orWhereNull('item.school_id'))
                    ->where('item.is_published', true)->whereNull('item.deleted_at');
                $this->students->constrainDates($join, $filters, 'member.school_id', 'item.created_at', true);
            })
            ->select('member.student_id', 'subject.id as subject_id', 'subject.name as subject')
            ->selectRaw("COUNT(DISTINCT item.id) as contents, COUNT(DISTINCT CASE WHEN item.type = 'attachment' THEN item.id END) as attachments")
            ->groupBy('member.student_id', 'subject.id', 'subject.name')->get();
    }

    private function virtualClasses(ReportFilters $filters, Builder $audience, Builder $memberships): Collection
    {
        $query = $this->audienceItems('virtual_classes', $audience, $memberships, 'virtual_class_targets', 'virtual_class_id')
            ->where(fn (Builder $q) => $q->whereNull('item.class_id')->orWhere('item.target_type', '<>', 'all')
                ->orWhereExists(fn (Builder $match) => $this->studentMembership($match, $memberships)
                    ->whereColumn('member.class_id', 'item.class_id')))
            ->leftJoin('virtual_class_attendees as response', fn (JoinClause $join) => $join
                ->on('response.virtual_class_id', '=', 'item.id')->on('response.student_id', '=', 'student.id')
                ->on('response.school_id', '=', 'student.school_id'))
            ->selectRaw('COUNT(DISTINCT item.id) as virtual_classes, COUNT(DISTINCT response.virtual_class_id) as virtual_attendance');

        $this->students->constrainDates($query, $filters, 'student.school_id', 'item.scheduled_at', true);

        return $query->get();
    }

    private function discussions(ReportFilters $filters, Builder $audience, Builder $memberships): Collection
    {
        $comments = DB::table('discussion_comments as comment')
            ->join('discussion_topics as topic', fn (JoinClause $join) => $join->on('topic.id', '=', 'comment.topic_id')
                ->on('topic.school_id', '=', 'comment.school_id'))
            ->whereNull('topic.deleted_at')->where('topic.is_hidden', false)->whereNull('comment.deleted_at')
            ->select('topic.room_id', 'comment.school_id', 'comment.user_id')->distinct();
        $this->students->constrainDates($comments, $filters, 'comment.school_id', 'comment.created_at', true);

        $subject = DB::raw("COALESCE(item.subject_id, CASE WHEN item.scope_type = 'subject' THEN item.scope_id END)");
        $query = $this->audienceItems('discussion_rooms', $audience, $memberships, 'discussion_room_targets', 'discussion_room_id', $subject)
            ->where(fn (Builder $q) => $q->where('item.scope_type', '<>', 'class')
                ->orWhereExists(fn (Builder $match) => $this->studentMembership($match, $memberships)
                    ->whereColumn('member.class_id', 'item.scope_id')))
            ->leftJoinSub($comments, 'response', fn (JoinClause $join) => $join->on('response.room_id', '=', 'item.id')
                ->on('response.school_id', '=', 'student.school_id')->on('response.user_id', '=', 'student.id'))
            ->selectRaw('COUNT(DISTINCT item.id) as discussions, COUNT(DISTINCT response.room_id) as discussion_responses');

        return $this->discussionActivity($query, $filters)->get();
    }

    private function audienceItems(
        string $table, Builder $audience, Builder $memberships, string $targetsTable, string $targetKey,
        string|Expression $subject = 'item.subject_id',
    ): Builder {
        $target = fn (Builder $q, string $kind) => $q->selectRaw('1')->from("$targetsTable as target")
            ->whereColumn("target.$targetKey", 'item.id')->where('target.kind', $kind);

        return (clone $audience)
            ->join("$table as item", 'item.school_id', '=', 'student.school_id')->whereNull('item.deleted_at')
            ->leftJoin('subjects as subject', fn (JoinClause $join) => $join->on('subject.id', '=', $subject)
                ->on('subject.school_id', '=', 'student.school_id'))
            ->where(fn (Builder $q) => $q->whereNull($subject)->orWhereNotNull('subject.id'))
            ->where(function (Builder $q) use ($memberships, $target) {
                $q->where('item.target_type', 'all')
                    ->orWhereExists(fn (Builder $match) => $target($match, 'user')->whereColumn('target.target_id', 'student.id'))
                    ->orWhere(fn (Builder $roles) => $roles->where('item.target_type', 'specific_roles')
                        ->whereExists(fn (Builder $match) => $target($match, 'role')
                            ->join('role_user as user_role', 'user_role.role_id', '=', 'target.target_id')
                            ->whereColumn('user_role.user_id', 'student.id')))
                    ->orWhere(fn (Builder $jobs) => $jobs->where('item.target_type', 'job_titles')
                        ->whereExists(fn (Builder $match) => $target($match, 'job_title')
                            ->whereColumn('target.target_id', 'student.job_title_id')))
                    ->orWhere(fn (Builder $students) => $students->where('item.target_type', 'students')
                        ->where(fn (Builder $narrow) => $narrow
                            ->where(fn (Builder $all) => $all->whereNull('item.class_ids')->whereNull('item.grade_levels'))
                            ->orWhereExists(fn (Builder $match) => $this->studentMembership($match, $memberships)
                                ->where(fn (Builder $classOrGrade) => $classOrGrade
                                    ->whereRaw($this->jsonContainsColumn('item.class_ids', 'member.class_id'))
                                    ->orWhereRaw($this->jsonContainsColumn('item.grade_levels', 'member.grade_level'))))));
            })
            ->select('student.id as student_id', 'subject.id as subject_id', 'subject.name as subject')
            ->groupBy('student.id', 'subject.id', 'subject.name');
    }

    private function studentMembership(Builder $query, Builder $memberships): Builder
    {
        return $query->selectRaw('1')->fromSub($memberships, 'member')
            ->whereColumn('member.student_id', 'student.id')->whereColumn('member.school_id', 'student.school_id');
    }

    private function jsonContainsColumn(string $json, string $column): string
    {
        return "(JSON_CONTAINS($json, CAST($column AS CHAR)) OR JSON_CONTAINS($json, JSON_QUOTE(CAST($column AS CHAR))))";
    }

    private function discussionActivity(Builder $query, ReportFilters $filters): Builder
    {
        return $query->where(function (Builder $q) use ($filters) {
            foreach ($this->rangeGroups($filters) as [$start, $end, $schoolIds]) {
                $q->orWhere(fn (Builder $school) => $school->whereIn('student.school_id', $schoolIds)
                    ->where(function (Builder $activity) use ($start, $end) {
                        $inRange = fn (Builder $part, string $date) => $part->where($date, '>=', $start)->where($date, '<', $end);
                        $activity->where(fn (Builder $created) => $inRange($created, 'item.created_at'))
                            ->orWhere(fn (Builder $latest) => $inRange($latest, 'item.last_activity_at'))
                            ->orWhereExists(fn (Builder $topics) => $topics->selectRaw('1')->from('discussion_topics as recent')
                                ->whereColumn('recent.room_id', 'item.id')->whereColumn('recent.school_id', 'item.school_id')
                                ->whereNull('recent.deleted_at')->where('recent.is_hidden', false)
                                ->where(fn (Builder $topic) => $topic
                                    ->where(fn (Builder $created) => $inRange($created, 'recent.created_at'))
                                    ->orWhereExists(fn (Builder $comments) => $inRange($comments->selectRaw('1')
                                        ->from('discussion_comments as recent_comment')->whereNull('recent_comment.deleted_at')
                                        ->whereColumn('recent_comment.topic_id', 'recent.id')
                                        ->whereColumn('recent_comment.school_id', 'recent.school_id'), 'recent_comment.created_at'))));
                    }));
            }
        });
    }

    private function rangeGroups(ReportFilters $filters): array
    {
        $groups = [];
        foreach ($filters->schoolRanges as $schoolId => [$from, $to]) {
            $key = "$from/$to";
            $groups[$key] ??= [$from, CarbonImmutable::parse($to)->addDay()->toDateString(), []];
            $groups[$key][2][] = $schoolId;
        }

        return $groups;
    }
}
