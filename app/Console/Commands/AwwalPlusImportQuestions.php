<?php

namespace App\Console\Commands;

use App\Support\AwwalPlus\AwwalPlusQuestionSync;
use App\Support\AwwalPlus\AwwalPlusSubjectSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class AwwalPlusImportQuestions extends Command
{
    private const LANG = 'sprint4.questions.plus.';

    private const IMPORTED_AT_KEY = 'awwal-plus-questions:imported-at';

    protected $signature = 'awwal-plus:import-questions {--chunk=500}';

    protected $description = 'استيراد أسئلة الأول بلس إلى بنوك الأسئلة';

    public function handle(AwwalPlusQuestionSync $questions, AwwalPlusSubjectSync $subjects): int
    {
        if (! config('awwal_plus.sync')) {
            $this->error(__(self::LANG.'disabled'));

            return self::FAILURE;
        }

        $chunk = filter_var($this->option('chunk'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($chunk === false) {
            $this->error(__(self::LANG.'invalid_chunk'));

            return self::FAILURE;
        }

        $unreadable = $this->unreadableTables($subjects);
        if ($unreadable !== []) {
            $this->error(__(self::LANG.'unreadable_tables', ['tables' => implode(', ', $unreadable)]));

            return self::FAILURE;
        }
        if (AwwalPlusQuestionSync::imageRoot() === null) {
            $this->warn(__(self::LANG.'unreadable_path'));
        }

        $lock = Cache::lock('awwal-plus-sync', 7200);
        if (! $lock->get()) {
            $this->error(__(self::LANG.'busy'));

            return self::FAILURE;
        }

        try {
            $counts = $questions->import($chunk, function (int $processed, int $lastId, float $seconds, float $memory): void {
                $this->line(__(self::LANG.'progress', [
                    'processed' => $processed, 'id' => $lastId, 'seconds' => round($seconds, 2), 'memory' => $memory,
                ]));
            });
            $summary = Cache::get(AwwalPlusSubjectSync::LAST_RUN_KEY, []);
            $summary['questions'] = $counts;
            Cache::forever(AwwalPlusSubjectSync::LAST_RUN_KEY, $summary);
            Cache::forever(self::IMPORTED_AT_KEY, now()->toDateTimeString());
        } catch (Throwable $exception) {
            $this->error(__(self::LANG.'error', ['error' => $subjects->shortError($exception)]));

            return self::FAILURE;
        } finally {
            $lock->release();
        }

        $this->printCounts($counts);

        return self::SUCCESS;
    }

    private function unreadableTables(AwwalPlusSubjectSync $subjects): array
    {
        $unreadable = [];
        foreach (config('awwal_plus.question_usage_tables') as $table) {
            try {
                $subjects->plus()->table($table)->selectRaw('1')->limit(1)->get();
            } catch (Throwable) {
                $unreadable[] = $table;
            }
        }

        return $unreadable;
    }

    private function printCounts(array $counts): void
    {
        $rows = [];
        foreach ($counts as $name => $count) {
            $label = __(self::LANG.'counts.'.$name);
            if (is_array($count)) {
                $rows[] = [$label, array_sum($count)];
                foreach ($count as $detail => $amount) {
                    $rows[] = ["  $detail", $amount];
                }
            } else {
                $rows[] = [$label, $count];
            }
        }
        $this->table([__(self::LANG.'metric'), __(self::LANG.'value')], $rows);
    }
}
