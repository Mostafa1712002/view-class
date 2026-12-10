<?php

namespace App\Console\Commands;

use App\Services\ExamAttempts;
use Illuminate\Console\Command;

class ExamsFinishOverdue extends Command
{
    protected $signature = 'exams:finish-overdue';

    protected $description = 'Submit overdue exam attempts using their saved answers';

    public function handle(ExamAttempts $attempts): int
    {
        $this->info('finalized: '.$attempts->finishOverdue(settleExits: true));

        return self::SUCCESS;
    }
}
