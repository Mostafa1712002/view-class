<?php

namespace App\Modules\ReportsCenter\Repositories;

use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class LoginActivityQuery
{
    public function __construct(private StudentQuery $students) {}

    public function loggedUsers(ReportFilters $filters): Builder
    {
        return $this->events($filters)
            ->select('login_events.school_id', 'login_events.user_id')
            ->groupBy('login_events.school_id', 'login_events.user_id');
    }

    public function schoolDayCounts(ReportFilters $filters, array $userIds): Collection
    {
        $weekday = DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%w', login_events.occurred_at) IN ('0', '1', '2', '3', '4')"
            : 'DAYOFWEEK(login_events.occurred_at) BETWEEN 1 AND 5';

        return $this->events($filters, $userIds)->whereRaw($weekday)
            ->select('login_events.user_id')
            ->selectRaw('COUNT(DISTINCT DATE(login_events.occurred_at)) as day_count')
            ->groupBy('login_events.user_id')->pluck('day_count', 'user_id');
    }

    public function latest(ReportFilters $filters): Builder
    {
        return $this->events($filters)->select('login_events.user_id')
            ->selectRaw('MAX(login_events.occurred_at) as occurred_at')->groupBy('login_events.user_id');
    }

    private function events(ReportFilters $filters, ?array $userIds = null): Builder
    {
        $logged = DB::table('activity_logs')
            ->join('users as owner', fn ($join) => $join->on('owner.id', '=', 'activity_logs.user_id')
                ->on('owner.school_id', '=', 'activity_logs.school_id')->whereNull('owner.deleted_at'))
            ->where('activity_logs.action', 'login')
            ->select('activity_logs.school_id', 'activity_logs.user_id', 'activity_logs.created_at as occurred_at')
            ->when($userIds !== null, fn ($query) => $query->whereIntegerInRaw('activity_logs.user_id', $userIds));
        $legacy = DB::table('users')->whereNull('deleted_at')
            ->select('school_id', 'id as user_id', 'last_login_at as occurred_at')
            ->when($userIds !== null, fn ($query) => $query->whereIntegerInRaw('id', $userIds));

        $this->students->constrainDates($logged, $filters, 'activity_logs.school_id', 'activity_logs.created_at', true);
        $this->students->constrainDates($legacy, $filters, 'school_id', 'last_login_at', true);

        return DB::query()->fromSub($logged->unionAll($legacy), 'login_events');
    }
}
