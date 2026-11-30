<?php

namespace App\Modules\ReportsCenter\Support;

use Carbon\CarbonImmutable;

final class SchoolWeek
{
    public static function weekdays(string $from, string $to): array
    {
        $start = CarbonImmutable::parse($from);
        $days = max(0, (int) $start->diffInDays(CarbonImmutable::parse($to), false) + 1);
        $counts = array_fill(0, 5, intdiv($days, 7));
        for ($offset = 0; $offset < $days % 7; $offset++) {
            $weekday = ($start->dayOfWeek + $offset) % 7;
            if ($weekday < 5) {
                $counts[$weekday]++;
            }
        }

        return $counts;
    }
}
