<?php

namespace App\Modules\ReportsCenter\Actions;

use App\Modules\ReportsCenter\Repositories\Contracts\AttendanceReportRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Support\Collection;

final class SendAttendanceMessages
{
    public function __construct(
        private AttendanceReportRepository $attendance,
        private PrepareAttendanceMessage $prepare,
    ) {}

    public function execute(int $senderId, ReportFilters $filters, array $data): int
    {
        return $this->attendance->sendMessages($senderId, $filters, fn (): Collection => $this->prepare->execute($filters, $data)
            ->filter(fn (array $message) => $message['recipients'] !== [])->values());
    }
}
