<?php

namespace App\Support\AwwalPlus;

use App\Models\AwwalPlusSyncRun;
use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Throwable;
use WeakMap;

final class AwwalPlusSyncLog
{
    public const TRIGGERS = ['schedule', 'button', 'command'];

    private const ENTITIES = ['subjects', 'skills', 'questions'];

    /** @var WeakMap<Connection, bool>|null */
    private static ?WeakMap $tables = null;

    private static array $conflicts = [];

    public static function available(): bool
    {
        if (! config('awwal_plus.sync')) {
            return false;
        }

        $connection = DB::connection();
        self::$tables ??= new WeakMap;

        return self::$tables[$connection] ??= $connection->getSchemaBuilder()->hasTable('awwal_plus_sync_runs');
    }

    public static function conflict(string $entity, array $entry): void
    {
        if (! isset(self::$conflicts[$entity])) {
            return;
        }

        self::$conflicts[$entity]['total']++;
        if (count(self::$conflicts[$entity]['entries']) < 50) {
            self::$conflicts[$entity]['entries'][] = $entry;
        }
    }

    public function run(string $entity, string $trigger, callable $stage): array
    {
        if (! config('awwal_plus.sync')) {
            return $stage();
        }

        $startedAt = now();
        $start = hrtime(true);
        self::$conflicts[$entity] = ['total' => 0, 'entries' => []];
        $counts = null;
        $failure = null;

        try {
            $counts = $stage();

            return $counts;
        } catch (Throwable $exception) {
            $failure = $exception;

            throw $exception;
        } finally {
            $conflicts = self::$conflicts[$entity];
            unset(self::$conflicts[$entity]);
            if (! isset($counts['skipped'])) {
                $this->record($entity, $trigger, $counts, $conflicts, $startedAt, $start, $failure);
            }
        }
    }

    private function record(
        string $entity,
        string $trigger,
        ?array $counts,
        array $conflicts,
        CarbonInterface $startedAt,
        int $start,
        ?Throwable $failure,
    ): void {
        try {
            $finishedAt = now();
            $seconds = round((hrtime(true) - $start) / 1e9, 2);
            if (! self::available()) {
                return;
            }

            $pulledKeys = $entity === 'questions'
                ? ['copies_added', 'copies_updated', 'archived_deleted_in_plus', 'moved']
                : ['added', 'updated', 'deleted'];

            AwwalPlusSyncRun::create([
                'entity' => $entity,
                'trigger' => $trigger,
                'status' => $failure === null ? 'ok' : 'failed',
                'pulled' => array_sum(Arr::only($counts ?? [], $pulledKeys)),
                'pushed' => $counts['pushed'] ?? 0,
                'conflicts' => $counts['conflicts'] ?? $conflicts['total'],
                'counts' => $counts,
                'details' => $conflicts['entries'] === [] ? null : ['conflicts' => $conflicts['entries']],
                'error' => $failure === null ? null : AwwalPlusSubjectSync::shortError($failure),
                'started_at' => $startedAt,
                'finished_at' => $finishedAt,
                'seconds' => $seconds,
            ]);
        } catch (Throwable $exception) {
            self::reportFailure($exception);
        }
    }

    public function prune(): void
    {
        try {
            if (self::available()) {
                // ponytail: Keep 30 days of run history.
                AwwalPlusSyncRun::where('started_at', '<', now()->subDays(30))->delete();
            }
        } catch (Throwable $exception) {
            self::reportFailure($exception);
        }
    }

    public static function latestRuns(): array
    {
        $runs = [];
        foreach (self::ENTITIES as $entity) {
            $query = AwwalPlusSyncRun::where('entity', $entity)->latest('started_at')->orderByDesc('id');
            $latest = $query->first();
            $lastOk = $latest?->status === 'failed' ? $query->where('status', 'ok')->first() : $latest;
            $runs[$entity] = ['latest' => $latest, 'last_ok_at' => $lastOk?->started_at];
        }

        return $runs;
    }

    public static function subjectsAreStale(?CarbonInterface $lastOkAt): bool
    {
        return $lastOkAt === null || $lastOkAt->lt(now()->subMinutes(30));
    }

    private static function reportFailure(Throwable $exception): void
    {
        try {
            report($exception);
        } catch (Throwable) {
            // A reporting failure must leave the sync outcome intact.
        }
    }
}
