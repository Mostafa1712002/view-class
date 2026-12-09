<?php

namespace App\Console\Commands;

use App\Support\AwwalPlus\AwwalPlusSubjectSync;
use App\Support\AwwalPlus\AwwalPlusSyncLog;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Throwable;

class AwwalPlusSync extends Command
{
    protected $signature = 'awwal-plus:sync {--trigger=command}';

    protected $description = 'مزامنة المواد الجاهزة والمهارات والأسئلة مع الأول بلس';

    public function handle(AwwalPlusSubjectSync $sync): int
    {
        if (! config('awwal_plus.sync')) {
            $this->info(__('sprint4.subjects.plus.disabled'));

            return self::SUCCESS;
        }

        $trigger = $this->option('trigger');
        if (! in_array($trigger, AwwalPlusSyncLog::TRIGGERS, true)) {
            $this->error('Expected --trigger to be schedule, button, or command.');

            return self::FAILURE;
        }

        try {
            $counts = $sync->pull(withSkills: true, trigger: $trigger);
        } catch (Throwable $exception) {
            report($exception);
            $this->error(__('sprint4.subjects.plus.error'));

            return self::FAILURE;
        }

        $this->info(($counts['busy'] ?? false)
            ? __('sprint4.subjects.plus.busy')
            : __('sprint4.subjects.plus.summary', Arr::except($counts, ['skills', 'questions'])));

        if (isset($counts['skills'])) {
            $this->info(__('sprint4.skills.plus.summary', Arr::except($counts['skills'], 'issues')));
            $this->info(__('sprint4.skills.plus.issues', $counts['skills']['issues']));
        }
        if (isset($counts['questions']['checked'])) {
            $this->info(__('sprint4.questions.plus.summary', $counts['questions']));
        }

        return self::SUCCESS;
    }
}
