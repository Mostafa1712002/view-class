<?php

namespace App\Modules\ReportsCenter\Repositories\Contracts;

use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Support\Collection;

interface LoginReportRepository
{
    public function schools(ReportFilters $filters): Collection;

    public function activeStudents(ReportFilters $filters, int $schoolId): Collection;
}
