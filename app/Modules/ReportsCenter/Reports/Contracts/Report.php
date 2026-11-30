<?php

namespace App\Modules\ReportsCenter\Reports\Contracts;

use App\Modules\ReportsCenter\Support\ReportFilters;

interface Report
{
    public function filters(): array;

    public function rules(): array;

    public function columns(ReportFilters $filters): array;

    /** Returns rows and any report-specific totals, notes and metadata. */
    public function rows(ReportFilters $filters): array;

    /** Maps drill keys to methods returning complete result payloads. */
    public function drills(): array;
}
