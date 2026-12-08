<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

final class PlatformCalendar
{
    public static function enabled(): bool
    {
        return (bool) config('academic_calendar.platform');
    }

    public static function orderSchoolFirst(Builder $query, string $expression): Builder
    {
        $base = $query->getQuery();
        $base->orders = [['type' => 'Raw', 'sql' => $expression], ...($base->orders ?? [])];

        return $query;
    }
}
