<?php

namespace App\Support;

use App\Models\School;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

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

    /** @return array<int, int> School counts keyed by effective current year ID. */
    public static function currentYearSchoolCounts(Collection $years): array
    {
        $ownYears = $years->whereNotNull('school_id')->unique('school_id')->keyBy('school_id');
        $schoolCounts = School::whereKey($ownYears->keys()->all())->pluck('id')
            ->mapWithKeys(fn ($schoolId) => [$ownYears[$schoolId]->id => 1])
            ->all();

        $platformYear = $years->firstWhere('school_id', '===', null);
        if ($platformYear) {
            $schoolCounts[$platformYear->id] = School::count() - count($schoolCounts);
        }

        return $schoolCounts;
    }
}
