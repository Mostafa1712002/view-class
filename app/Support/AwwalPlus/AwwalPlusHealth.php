<?php

namespace App\Support\AwwalPlus;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class AwwalPlusHealth
{
    public const CACHE_KEY = 'awwal-plus-sync:health';

    private const WRITE_TABLES = [
        'subjects', 'classroom_subject', 'skills', 'skill_weeks', 'skill_classroom',
        'questions', 'classroom_question',
    ];

    public function check(): array
    {
        $result = ['status' => 'ok', 'checked_at' => now()->toDateTimeString(), 'items' => []];
        if (! config('awwal_plus.sync')) {
            return $result;
        }

        try {
            $plus = DB::connection(config('awwal_plus.connection'));
            $plus->select('select 1', [], false);
            $result['items'][] = $this->item('connection', 'ok', 'Connected');
        } catch (Throwable $exception) {
            $plus = null;
            $result['items'][] = $this->error('connection', $exception);
        }

        if ($plus !== null) {
            $result['items'][] = $this->inspect('grants', fn () => $this->grants($plus));
            $result['items'][] = $this->inspect('subject_usage', fn () => $this->subjectUsage($plus));
        }
        $result['items'][] = $this->inspect('images_path', $this->imagesPath(...));
        $result['items'][] = $this->inspect('import', $this->importStatus(...));
        $lastRuns = $this->inspect('last_runs', $this->lastRuns(...));
        if ($lastRuns !== null) {
            $result['items'][] = $lastRuns;
        }

        $levels = array_column($result['items'], 'level');
        $result['status'] = match (true) {
            in_array('error', $levels, true) => 'error',
            in_array('warning', $levels, true) => 'warning',
            default => 'ok',
        };

        try {
            Cache::forever(self::CACHE_KEY, $result);
        } catch (Throwable $exception) {
            $result['status'] = 'error';
            $result['items'][] = $this->error('cache', $exception);
        }

        return $result;
    }

    public function cached(): ?array
    {
        return config('awwal_plus.sync') ? Cache::get(self::CACHE_KEY) : null;
    }

    private function grants(Connection $plus): array
    {
        $readTables = array_unique(array_merge(
            ['classrooms', 'grades'],
            config('awwal_plus.skill_usage_tables'),
            config('awwal_plus.question_usage_tables'),
        ));
        $tables = array_fill_keys(self::WRITE_TABLES, ['SELECT', 'INSERT', 'UPDATE', 'DELETE'])
            + array_fill_keys($readTables, ['SELECT']);

        $missing = [];
        $grammar = $plus->getQueryGrammar();
        $plus->beginTransaction();
        try {
            foreach ($tables as $table => $privileges) {
                $quoted = $grammar->wrapTable($table);
                $failed = [];
                foreach ($privileges as $privilege) {
                    try {
                        match ($privilege) {
                            'SELECT' => $plus->select("select * from $quoted where 1 = 0", [], false),
                            'INSERT' => $plus->statement("insert into $quoted select * from $quoted where 1 = 0"),
                            'UPDATE' => $this->probeUpdate($plus, $table, $quoted),
                            'DELETE' => $plus->statement("delete from $quoted where 1 = 0"),
                        };
                    } catch (Throwable) {
                        $failed[] = $privilege;
                    }
                }
                if ($failed !== []) {
                    $missing[] = "$table: ".implode(', ', $failed);
                }
            }
        } finally {
            $plus->rollBack();
        }

        return $this->item('grants', $missing === [] ? 'ok' : 'error', $missing ?: 'Required privileges available');
    }

    private function probeUpdate(Connection $plus, string $table, string $quoted): void
    {
        $columns = $plus->getSchemaBuilder()->getColumnListing($table);
        if ($columns === []) {
            throw new RuntimeException("No columns found for $table");
        }

        $column = $plus->getQueryGrammar()->wrap($columns[0]);
        $plus->statement("update $quoted set $column = $column where 1 = 0");
    }

    private function subjectUsage(Connection $plus): array
    {
        $unreadable = [];
        foreach (AwwalPlusSubjectSync::SUBJECT_USAGE_TABLES as $table) {
            try {
                $quoted = $plus->getQueryGrammar()->wrapTable($table);
                $plus->select("select * from $quoted where 1 = 0", [], false);
            } catch (Throwable) {
                $unreadable[] = $table;
            }
        }

        return $this->item('subject_usage', $unreadable === [] ? 'ok' : 'warning', $unreadable ?: 'Usage tables readable');
    }

    private function imagesPath(): array
    {
        $root = AwwalPlusQuestionSync::imageRoot();
        if ($root === null) {
            return $this->item('images_path', 'warning', 'Questions path is unset or unreadable');
        }

        $uploads = $root.'/uploads/questions';
        if (! is_dir($uploads) || ! is_writable($uploads)) {
            return $this->item('images_path', 'warning', 'Question upload directory is missing or unwritable');
        }

        return $this->item('images_path', 'ok', $uploads);
    }

    private function importStatus(): array
    {
        if (Cache::has(AwwalPlusQuestionSync::IMPORTED_AT_KEY)) {
            return $this->item('import', 'ok', 'Import marker present');
        }

        if (DB::table('awwal_plus_questions')->exists()) {
            return $this->item('import', 'error', 'Import marker missing for existing question links');
        }

        return $this->item('import', 'warning', 'Questions have yet to be imported');
    }

    private function lastRuns(): ?array
    {
        if (! AwwalPlusSyncLog::available()) {
            return null;
        }

        $runs = AwwalPlusSyncLog::latestRuns();
        $stale = AwwalPlusSyncLog::subjectsAreStale($runs['subjects']['last_ok_at']);
        $detail = [];
        foreach ($runs as $entity => $run) {
            $detail[$entity] = [
                'latest' => $run['latest']?->toArray(),
                'last_ok_at' => $run['last_ok_at']?->toDateTimeString(),
            ];
        }

        return $this->item('last_runs', $stale ? 'error' : 'ok', $detail);
    }

    private function inspect(string $key, callable $check): ?array
    {
        try {
            return $check();
        } catch (Throwable $exception) {
            return $this->error($key, $exception);
        }
    }

    private function error(string $key, Throwable $exception): array
    {
        return $this->item($key, 'error', AwwalPlusSubjectSync::shortError($exception));
    }

    private function item(string $key, string $level, string|array $detail): array
    {
        return ['key' => $key, 'level' => $level, 'detail' => $detail];
    }
}
