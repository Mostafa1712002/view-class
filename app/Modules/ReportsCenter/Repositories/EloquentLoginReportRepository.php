<?php

namespace App\Modules\ReportsCenter\Repositories;

use App\Models\User;
use App\Modules\ReportsCenter\Repositories\Contracts\LoginReportRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class EloquentLoginReportRepository implements LoginReportRepository
{
    public function __construct(
        private StudentQuery $students,
        private LoginActivityQuery $activity,
    ) {}

    public function schools(ReportFilters $filters): Collection
    {
        $counts = $this->activeWithLogins($filters)
            ->select('users.school_id')
            ->selectRaw('COUNT(*) as active_count, COUNT(logged.user_id) as login_count')
            ->groupBy('users.school_id');

        return DB::table('schools')->whereNull('schools.deleted_at')
            ->whereIntegerInRaw('schools.id', array_keys($filters->schoolRanges))
            ->leftJoinSub($counts, 'counts', 'schools.id', '=', 'counts.school_id')
            ->orderBy('schools.sort_order')->orderBy('schools.name_ar')->orderBy('schools.id')
            ->limit(ReportFilters::LIMIT)->get([
                'schools.id', 'schools.name', 'schools.name_ar', 'counts.active_count', 'counts.login_count',
            ]);
    }

    public function activeStudents(ReportFilters $filters, int $schoolId): Collection
    {
        $scopedFilters = new ReportFilters(
            $filters->values, array_intersect_key($filters->schoolRanges, [$schoolId => true]),
            $filters->from, $filters->to, $filters->notes,
        );
        $students = $this->activeWithLogins($scopedFilters)
            ->select('users.*')->selectRaw('CASE WHEN logged.user_id IS NULL THEN 0 ELSE 1 END as logged_in')
            ->orderByDesc('logged_in')->orderBy('users.name')->orderBy('users.id')->limit(ReportFilters::LIMIT);

        return $this->students->withPlacement($students, $scopedFilters)->get()
            ->map(fn (User $student) => [
                '_id' => $student->id,
                'name' => $student->name,
                'national_id' => $student->national_id,
                'username' => $student->username,
                'login_status' => $student->logged_in ? __('reports_center.logged_in') : __('reports_center.not_logged_in'),
                'last_activity' => $student->last_login_at?->toDateString(),
            ] + $this->students->placement($student));
    }

    private function activeWithLogins(ReportFilters $filters): Builder
    {
        return $this->students->query($filters)->where('users.is_active', true)->where('users.status', 'active')
            ->leftJoinSub($this->activity->loggedUsers($filters), 'logged', fn ($join) => $join
                ->on('logged.school_id', '=', 'users.school_id')->on('logged.user_id', '=', 'users.id'));
    }
}
