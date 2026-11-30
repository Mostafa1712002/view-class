<?php

namespace App\Modules\ReportsCenter\Repositories;

use App\Models\ActivityLog;
use App\Models\InternalMail;
use App\Models\User;
use App\Modules\Mail\Repositories\Contracts\MailboxRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\TeacherReportRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class EloquentTeacherReportRepository implements TeacherReportRepository
{
    public function __construct(
        private TeacherQuery $teachers,
        private StudentQuery $dates,
        private LoginActivityQuery $logins,
        private MailboxRepository $mailbox,
    ) {}

    public function teachers(ReportFilters $filters, ?int $id = null): Collection
    {
        return $this->teachers->named($filters)->when($id !== null, fn ($q) => $q->whereKey($id))
            ->orderBy('users.name')->orderBy('users.id')->limit(ReportFilters::LIMIT)->get();
    }

    public function absence(ReportFilters $filters): Collection
    {
        $period = $filters->get('type', 'period') === 'period' ? 'IS NOT NULL' : 'IS NULL';
        $absent = "status IN ('absent', 'excused') AND period $period";
        $excused = "$absent AND status = 'excused'";
        $counts = DB::table('teacher_attendances')->whereNull('deleted_at')
            ->select('teacher_id', 'school_id')->groupBy('teacher_id', 'school_id')
            ->selectRaw("SUM(CASE WHEN $absent THEN 1 ELSE 0 END) as total_count")
            ->selectRaw("SUM(CASE WHEN $excused THEN 1 ELSE 0 END) as excused_count")
            ->selectRaw("COUNT(DISTINCT CASE WHEN period IS NULL AND status IN ('present','late') THEN date END) as day_presence");
        $this->dates->constrainDates($counts, $filters, 'school_id', 'date');

        return $this->teachers->named($filters)->leftJoinSub($counts, 'attendance', fn ($join) => $join
            ->on('attendance.teacher_id', '=', 'users.id')->on('attendance.school_id', '=', 'users.school_id'))
            ->addSelect('attendance.total_count', 'attendance.excused_count', 'attendance.day_presence')
            ->when($filters->get('display') === 'absence', fn ($q) => $q->where('attendance.total_count', '>', 0))
            ->when($filters->get('display') === 'presence', fn ($q) => $q
                ->where('attendance.total_count', 0)->where('attendance.day_presence', '>', 0))
            ->orderBy('users.name')->orderBy('users.id')->limit(ReportFilters::LIMIT)->get();
    }

    public function evaluations(ReportFilters $filters, ?User $teacher = null): Collection
    {
        $date = 'COALESCE(item.submitted_at, item.updated_at)';
        $query = DB::table('evaluations as item')
            ->joinSub($this->teachers->query($filters)->select('users.id', 'users.name', 'users.school_id'),
                'owner', fn ($join) => $join->on('owner.id', '=', 'item.subject_id')->on('owner.school_id', '=', 'item.school_id'))
            ->where('item.subject_type', 'user')->whereNull('item.deleted_at')
            ->whereIn('item.status', ['completed', 'approved', 'locked']);
        $this->dates->constrainDates($query, $filters, 'item.school_id', DB::raw($date), true);

        if ($teacher) {
            return $query->where('owner.id', $teacher->id)
                ->leftJoin('evaluation_forms as form', fn ($join) => $join->on('form.id', '=', 'item.form_id')
                    ->where(fn ($q) => $q->whereColumn('form.school_id', 'item.school_id')->orWhereNull('form.school_id')))
                ->leftJoin('users as evaluator', fn ($join) => $join->on('evaluator.id', '=', 'item.evaluator_id')
                    ->where(fn ($q) => $q->whereColumn('evaluator.school_id', 'item.school_id')->orWhereNull('evaluator.school_id'))
                    ->whereNull('evaluator.deleted_at'))
                ->select('item.*', 'form.title as form', 'evaluator.name as evaluator')->selectRaw("$date as evaluated_at")
                ->orderByDesc('evaluated_at')->orderByDesc('item.id')->limit(ReportFilters::LIMIT)->get();
        }

        $ranked = $query->select('owner.id as teacher_id', 'item.school_id', 'item.grade_label')
            ->selectRaw("$date as evaluated_at, COUNT(*) OVER (PARTITION BY owner.id) as evaluation_count")
            ->selectRaw('AVG(item.percentage) OVER (PARTITION BY owner.id) as average_rate')
            ->selectRaw("ROW_NUMBER() OVER (PARTITION BY owner.id ORDER BY $date DESC, item.id DESC) as recency");

        return DB::query()->fromSub($ranked, 'latest')->where('recency', 1)
            ->join('schools', 'schools.id', '=', 'latest.school_id')->whereNull('schools.deleted_at')
            ->join('users', 'users.id', '=', 'latest.teacher_id')->select('latest.*', 'users.name')
            ->selectRaw("COALESCE(NULLIF(schools.name_ar, ''), schools.name) as school")
            ->orderBy('users.name')->orderBy('latest.teacher_id')->limit(ReportFilters::LIMIT)->get();
    }

    public function points(ReportFilters $filters, array $calendars): Collection
    {
        $scores = DB::table('point_transactions')->select('school_id', 'user_id')->groupBy('school_id', 'user_id');
        $ranges = [];
        foreach ($calendars as $id => $calendar) {
            foreach (['year', 'current_term'] as $period) {
                $dates = $calendar[$period];
                if ($dates?->start_date && $dates?->end_date) {
                    [$from, $to] = $ranges[$id] ?? [$dates->start_date, $dates->end_date];
                    $ranges[$id] = [min($from, $dates->start_date), max($to, $dates->end_date)];
                }
            }
        }
        $this->dates->constrainDates($scores, new ReportFilters([], $ranges, $filters->from, $filters->to, []),
            'school_id', 'created_at', true);
        foreach (['year', 'current_term'] as $period) {
            $conditions = [];
            $bindings = [];
            foreach ($calendars as $id => $calendar) {
                $dates = $calendar[$period];
                if ($dates?->start_date && $dates?->end_date) {
                    $conditions[] = '(school_id = ? AND created_at BETWEEN ? AND ?)';
                    array_push($bindings, $id, $dates->start_date.' 00:00:00', $dates->end_date.' 23:59:59');
                }
            }
            $expression = $conditions ? 'SUM(CASE WHEN '.implode(' OR ', $conditions).' THEN points ELSE 0 END)' : 'NULL';
            $scores->selectRaw("$expression as {$period}_points", $bindings);
        }

        $yearSchools = array_keys(array_filter($calendars, fn ($calendar) => $calendar['year']->start_date && $calendar['year']->end_date));
        $placeholders = implode(',', array_fill(0, count($yearSchools), '?'));
        $year = $yearSchools ? "CASE WHEN users.school_id IN ($placeholders) THEN COALESCE(scores.year_points, 0) END" : 'NULL';

        return $this->teachers->named($filters)->leftJoinSub($scores, 'scores', fn ($join) => $join
            ->on('scores.user_id', '=', 'users.id')->on('scores.school_id', '=', 'users.school_id'))
            ->addSelect('scores.current_term_points')->selectRaw("$year as year_points", $yearSchools)
            ->orderByDesc('year_points')->orderBy('users.name')->orderBy('users.id')
            ->limit(ReportFilters::LIMIT)->get();
    }

    public function loginSchools(ReportFilters $filters): Collection
    {
        $counts = $this->activeWithLogin($filters)->select('users.school_id')->groupBy('users.school_id')
            ->selectRaw('COUNT(*) as active_count, COUNT(logged.user_id) as login_count');

        return DB::table('schools')->whereNull('schools.deleted_at')
            ->whereIntegerInRaw('schools.id', array_keys($filters->schoolRanges))
            ->leftJoinSub($counts, 'counts', 'counts.school_id', '=', 'schools.id')
            ->orderBy('schools.sort_order')->orderBy('schools.name_ar')->orderBy('schools.id')
            ->limit(ReportFilters::LIMIT)->get(['schools.id', 'schools.name_ar', 'schools.name', 'counts.active_count', 'counts.login_count']);
    }

    public function loggedTeachers(ReportFilters $filters, int $schoolId): Collection
    {
        $scoped = new ReportFilters([], array_intersect_key($filters->schoolRanges, [$schoolId => true]), $filters->from, $filters->to, []);
        $latest = $this->logins->latest($scoped);

        return $this->activeWithLogin($scoped)->whereNotNull('logged.user_id')
            ->leftJoinSub($latest, 'latest', 'latest.user_id', '=', 'users.id')
            ->select('users.*', 'latest.occurred_at')->orderBy('users.name')->orderBy('users.id')->limit(ReportFilters::LIMIT)->get();
    }

    private function activeWithLogin(ReportFilters $filters): Builder
    {
        return $this->teachers->query($filters)->where('users.is_active', true)->where('users.status', 'active')
            ->leftJoinSub($this->logins->loggedUsers($filters), 'logged', fn ($join) => $join
                ->on('logged.user_id', '=', 'users.id')->on('logged.school_id', '=', 'users.school_id'));
    }

    public function reminderTargets(ReportFilters $filters, array $ids): Collection
    {
        return $this->teachers->query($filters)->whereIntegerInRaw('users.id', $ids)
            ->orderBy('users.id')->get(['users.id', 'users.school_id', 'users.name']);
    }

    public function sendReminders(int $sender, ReportFilters $filters, array $data): int
    {
        return DB::transaction(function () use ($sender, $filters, $data) {
            $teachers = $this->reminderTargets($filters, $data['ids']);
            foreach ($teachers as $teacher) {
                $mail = InternalMail::create([
                    'school_id' => $teacher->school_id, 'sender_id' => $sender,
                    'subject' => $data['subject'], 'body' => $data['body'], 'is_draft' => false,
                ]);
                $this->mailbox->syncRecipients($mail, [$teacher->id], false);
                ActivityLog::log('reports_center.message', __('reports_center.message_audit'), $mail, null, [
                    'teacher_id' => $teacher->id, 'school_id' => $teacher->school_id,
                ]);
            }

            return $teachers->count();
        });
    }
}
