<?php

namespace App\Modules\ReportsCenter\Repositories\Contracts;

use App\Models\User;
use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Support\Collection;

interface TeacherReportRepository
{
    public function teachers(ReportFilters $filters, ?int $id = null): Collection;

    public function absence(ReportFilters $filters): Collection;

    public function evaluations(ReportFilters $filters, ?User $teacher = null): Collection;

    public function points(ReportFilters $filters, array $calendars): Collection;

    public function loginSchools(ReportFilters $filters): Collection;

    public function loggedTeachers(ReportFilters $filters, int $schoolId): Collection;

    public function reminderTargets(ReportFilters $filters, array $ids): Collection;

    public function sendReminders(int $sender, ReportFilters $filters, array $data): int;
}
