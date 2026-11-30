<?php

namespace App\Modules\ReportsCenter\Repositories\Contracts;

use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Support\Collection;

interface PerformanceReportRepository
{
    public function students(ReportFilters $filters, ?int $studentId = null, bool $picker = false): Collection;

    /** @return array<int, array<int|string, array>> metrics keyed by student ID and subject ID */
    public function subjectMetrics(ReportFilters $filters, Collection $students): array;

    public function loginDays(ReportFilters $filters, Collection $students): Collection;
}
