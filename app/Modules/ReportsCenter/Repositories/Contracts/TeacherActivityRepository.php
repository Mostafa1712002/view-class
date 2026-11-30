<?php

namespace App\Modules\ReportsCenter\Repositories\Contracts;

use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Support\Collection;

interface TeacherActivityRepository
{
    public function metrics(ReportFilters $filters, Collection $teachers, array $kinds, bool $interactions = false): array;

    public function items(ReportFilters $filters, Collection $teachers, string $kind, array $options = []): Collection;

    public function prepMetrics(ReportFilters $filters, Collection $teachers): Collection;

    public function prepTotals(ReportFilters $filters, Collection $teachers): Collection;

    public function plans(ReportFilters $filters, Collection $teachers): Collection;

    public function classStudents(ReportFilters $filters, Collection $classes): Collection;

    public function virtualTotals(ReportFilters $filters, Collection $teachers): Collection;

    public function classLabels(ReportFilters $filters): Collection;
}
