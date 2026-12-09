<?php

namespace App\Console\Commands;

use App\Support\AwwalPlus\AwwalPlusSubjectSync;
use Illuminate\Console\Command;
use Throwable;

class AwwalPlusSync extends Command
{
    protected $signature = 'awwal-plus:sync';

    protected $description = 'مزامنة المواد الجاهزة مع الأول بلس';

    public function handle(AwwalPlusSubjectSync $sync): int
    {
        if (! config('awwal_plus.sync')) {
            $this->info(__('sprint4.subjects.plus.disabled'));

            return self::SUCCESS;
        }

        try {
            $counts = $sync->pull();
        } catch (Throwable $exception) {
            report($exception);
            $this->error(__('sprint4.subjects.plus.error'));

            return self::FAILURE;
        }

        $this->info(($counts['busy'] ?? false)
            ? __('sprint4.subjects.plus.busy')
            : __('sprint4.subjects.plus.summary', $counts));

        return self::SUCCESS;
    }
}
