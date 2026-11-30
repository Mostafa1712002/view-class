<?php

namespace App\Modules\ReportsCenter\Repositories\Contracts;

use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Support\Collection;

interface TeacherScheduleRepository
{
    public function slots(ReportFilters $filters, Collection $teachers): Collection;

    public function recording(ReportFilters $filters, Collection $teachers): array;
}
