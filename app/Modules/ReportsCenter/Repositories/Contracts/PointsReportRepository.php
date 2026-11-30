<?php

namespace App\Modules\ReportsCenter\Repositories\Contracts;

use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Support\Collection;

interface PointsReportRepository
{
    public function calendars(ReportFilters $filters): array;

    public function students(ReportFilters $filters, array $calendars, string $type): Collection;

    public function classes(ReportFilters $filters, array $calendars): Collection;
}
