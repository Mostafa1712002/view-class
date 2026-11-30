<?php

namespace App\Modules\ReportsCenter\Repositories\Contracts;

use App\Models\User;
use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Support\Collection;

interface StudentDetailsRepository
{
    public function directory(ReportFilters $filters): Collection;

    public function attendanceStatus(ReportFilters $filters): Collection;

    public function behavior(ReportFilters $filters): Collection;

    public function find(ReportFilters $filters, int $studentId): ?User;
}
