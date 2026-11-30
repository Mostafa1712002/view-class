<?php

namespace App\Modules\ReportsCenter\Repositories\Contracts;

use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Support\Collection;

interface AttendanceReportRepository
{
    public function records(ReportFilters $filters, ?int $studentId = null, string $kind = 'absence'): Collection;

    public function counts(ReportFilters $filters, string $kind): Collection;

    public function aggregate(ReportFilters $filters): Collection;

    public function placements(Collection $studentIds, ReportFilters $filters): Collection;

    public function messageTargets(ReportFilters $filters, string $kind, string $selection, array $ids, array $audiences): Collection;

    public function sendMessages(int $senderId, ReportFilters $filters, callable $resolveMessages): int;
}
