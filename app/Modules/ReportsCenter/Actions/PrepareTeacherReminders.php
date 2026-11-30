<?php

namespace App\Modules\ReportsCenter\Actions;

use App\Modules\ReportsCenter\Repositories\Contracts\TeacherReportRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use Illuminate\Support\Collection;

final class PrepareTeacherReminders
{
    public function __construct(private TeacherReportRepository $teachers) {}

    public function execute(ReportFilters $filters, array $ids): Collection
    {
        return $this->teachers->reminderTargets($filters, $ids)->map(fn ($teacher) => [
            'recipients' => [$teacher->name], 'tokens' => (object) [],
        ]);
    }
}
