<?php

namespace App\Modules\ReportsCenter\Actions;

use App\Models\ActivityLog;
use App\Models\User;
use Throwable;

final class RecordSuccessfulLogin
{
    public function execute(User $user): void
    {
        try {
            ActivityLog::logLogin($user);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
