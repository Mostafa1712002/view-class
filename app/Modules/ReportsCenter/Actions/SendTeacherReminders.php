<?php

namespace App\Modules\ReportsCenter\Actions;

use App\Modules\ReportsCenter\Repositories\Contracts\TeacherReportRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;

final class SendTeacherReminders
{
    public function __construct(private TeacherReportRepository $teachers) {}

    public function execute(int $senderId, ReportFilters $filters, array $data): int
    {
        return $this->teachers->sendReminders($senderId, $filters, $data);
    }
}
