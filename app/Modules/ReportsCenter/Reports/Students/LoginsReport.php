<?php

namespace App\Modules\ReportsCenter\Reports\Students;

use App\Modules\ReportsCenter\Repositories\Contracts\LoginReportRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\ScopeRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\StudentReport;
use Illuminate\Support\Facades\Validator;

final class LoginsReport extends StudentReport
{
    public function __construct(
        private LoginReportRepository $logins,
        private ScopeRepository $scope,
    ) {}

    public function filters(): array
    {
        return [
            'period' => ['kind' => 'period'],
            'school_ids' => ['kind' => 'checklist'],
        ];
    }

    public function rules(): array
    {
        return [];
    }

    public function columns(ReportFilters $filters): array
    {
        $columns = $this->makeColumns(['school', 'login_count' => 'link', 'active_students' => 'number', 'login_rate' => 'bar']);
        $columns[1] = $this->drillColumn($columns[1], 'users', 'school_id');

        return $columns;
    }

    public function rows(ReportFilters $filters): array
    {
        $rows = $this->logins->schools($filters)->map(function ($school) {
            $active = (int) $school->active_count;
            $logged = (int) $school->login_count;

            return [
                '_id' => $school->id,
                'school_id' => $school->id,
                'school' => $school->name_ar ?: $school->name,
                'login_count' => $logged,
                'active_students' => $active,
                'login_rate' => $active ? round(100 * $logged / $active, 1) : 0,
            ];
        })->all();

        return $this->result($rows, $this->columns($filters), $filters);
    }

    public function drills(): array
    {
        return ['users' => $this->users(...)];
    }

    private function users(ReportFilters $filters, array $parameters): array
    {
        $schoolId = (int) Validator::make($parameters, ['school_id' => 'required|integer|min:1'])->validate()['school_id'];
        abort_unless(isset($filters->schoolRanges[$schoolId]), 403);
        $schoolName = $this->scope->schools($schoolId)[$schoolId] ?? abort(403);
        $columns = $this->makeColumns(['name', 'national_id', 'username', 'grade', 'class', 'login_status' => 'badge', 'last_activity' => 'date']);
        $columns[3]['label'] = __('reports_center.section_id');

        return $this->result($this->logins->activeStudents($filters, $schoolId)->all(), $columns, $filters, [
            'title' => __('reports_center.login_users_title', ['school' => $schoolName]),
            'page_size' => 100,
        ]);
    }
}
