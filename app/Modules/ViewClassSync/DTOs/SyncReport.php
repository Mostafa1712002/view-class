<?php

namespace App\Modules\ViewClassSync\DTOs;

/**
 * Counters of one sync run. Holds ids and counts only — never names, national ids
 * or exception messages (those can carry personal data of minors).
 */
final class SyncReport
{
    /** @var array<int|string, array<string, array<string, int>>> scope (source school id | 'global') => entity => status => n */
    public array $counts = [];

    /** @var array<string, int> notes (skips, fallbacks, failures) => n */
    public array $notes = [];

    /** @var list<string> "entity source#id: ExceptionClass code" — no messages */
    public array $failures = [];

    public function add(int|string $scope, string $entity, string $status, int $n = 1): void
    {
        $this->counts[$scope][$entity][$status] = ($this->counts[$scope][$entity][$status] ?? 0) + $n;
    }

    public function note(string $what, int $n = 1): void
    {
        $this->notes[$what] = ($this->notes[$what] ?? 0) + $n;
    }

    /** Total of one status across every scope and entity (e.g. "created"). */
    public function total(string $status): int
    {
        $n = 0;
        foreach ($this->counts as $entities) {
            foreach ($entities as $statuses) {
                $n += $statuses[$status] ?? 0;
            }
        }

        return $n;
    }

    /** @return array<string, int> */
    public function entityTotals(string $entity): array
    {
        $out = [];
        foreach ($this->counts as $entities) {
            foreach ($entities[$entity] ?? [] as $status => $n) {
                $out[$status] = ($out[$status] ?? 0) + $n;
            }
        }

        return $out;
    }
}
