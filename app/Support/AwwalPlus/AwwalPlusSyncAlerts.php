<?php

namespace App\Support\AwwalPlus;

final class AwwalPlusSyncAlerts
{
    public function __construct(private AwwalPlusHealth $health) {}

    public function current(): array
    {
        if (! AwwalPlusSyncLog::available()) {
            return [];
        }

        $alerts = [];
        $runs = AwwalPlusSyncLog::latestRuns();
        foreach ($runs as $entity => $run) {
            $latest = $run['latest'];
            if ($latest?->status === 'failed') {
                $alerts[] = ['key' => 'run_failed', 'params' => [
                    'entity' => $entity,
                    'time' => $latest->started_at->toDateTimeString(),
                    'error' => $latest->error,
                ]];
            }
        }

        foreach ($this->health->cached()['items'] ?? [] as $item) {
            if ($item['level'] !== 'error') {
                continue;
            }

            $alert = match ($item['key']) {
                'connection' => ['key' => 'plus_unreachable', 'params' => []],
                'grants' => ['key' => 'grants_missing', 'params' => ['missing' => $item['detail']]],
                'import' => ['key' => 'import_marker_lost', 'params' => []],
                default => null,
            };
            if ($alert !== null) {
                $alerts[] = $alert;
            }
        }

        $lastOkAt = $runs['subjects']['last_ok_at'];
        if (AwwalPlusSyncLog::subjectsAreStale($lastOkAt)) {
            $alerts[] = ['key' => 'sync_stale', 'params' => [
                'last_ok_at' => $lastOkAt?->toDateTimeString() ?? 'never',
            ]];
        }

        return $alerts;
    }
}
