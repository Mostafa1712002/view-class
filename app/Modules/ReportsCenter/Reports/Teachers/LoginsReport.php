<?php

namespace App\Modules\ReportsCenter\Reports\Teachers;

use App\Modules\ReportsCenter\Repositories\Contracts\ScopeRepository;
use App\Modules\ReportsCenter\Repositories\Contracts\TeacherReportRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\TeacherReport;
use Illuminate\Support\Facades\Validator;

final class LoginsReport extends TeacherReport
{
    public function __construct(private TeacherReportRepository $teachers, private ScopeRepository $scope) {}

    public function filters(): array
    {
        return ['period' => ['kind' => 'period'], 'school_ids' => ['kind' => 'checklist']];
    }

    public function rules(): array
    {
        return [];
    }

    public function columns(ReportFilters $filters): array
    {
        $columns = $this->makeColumns(['school', 'teacher_login_count' => 'link', 'active_teachers' => 'number', 'teacher_login_ratio' => 'bar']);
        $columns[1] = $this->drillColumn($columns[1], 'users', 'school_id');

        return $columns;
    }

    public function rows(ReportFilters $filters): array
    {
        $rows = $this->teachers->loginSchools($filters)->map(fn ($row) => [
            '_id' => $row->id, 'school_id' => $row->id, 'school' => $row->name_ar ?: $row->name,
            'teacher_login_count' => (int) $row->login_count, 'active_teachers' => (int) $row->active_count,
            'teacher_login_ratio' => $this->rate((int) $row->login_count, (int) $row->active_count) ?? 0,
        ])->all();

        return $this->result($rows, $this->columns($filters), $filters);
    }

    public function drills(): array
    {
        return ['users' => $this->users(...)];
    }

    private function users(ReportFilters $filters, array $params): array
    {
        $id = (int) Validator::make($params, ['school_id' => 'required|integer|min:1'])->validate()['school_id'];
        abort_unless(isset($filters->schoolRanges[$id]), 403);
        $school = $this->scope->schools($id)[$id] ?? abort(403);
        $rows = $this->teachers->loggedTeachers($filters, $id)->map(fn ($user) => [
            '_id' => $user->id, ...$user->only(['name', 'username', 'national_id', 'specialization', 'phone']),
            'last_activity' => substr(max($user->occurred_at, $user->last_login_at?->toDateTimeString() ?? ''), 0, 10),
        ])->all();

        return $this->result($rows, $this->makeColumns(['name', 'username', 'national_id', 'specialization', 'phone', 'last_activity' => 'date']),
            $filters, ['title' => __('reports_center.login_users_title', ['school' => $school]), 'page_size' => 1000]);
    }
}
