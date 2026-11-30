<?php

namespace App\Modules\ReportsCenter\Reports\Contracts;

use App\Modules\ReportsCenter\Support\ReportFilters;

interface PickerReport extends Report
{
    public function picker(ReportFilters $filters): array;
}
