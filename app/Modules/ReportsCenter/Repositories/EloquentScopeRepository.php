<?php

namespace App\Modules\ReportsCenter\Repositories;

use App\Models\AcademicYear;
use App\Models\School;
use App\Modules\ReportsCenter\Repositories\Contracts\ScopeRepository;
use App\Support\PlatformCalendar;
use Illuminate\Support\Facades\DB;

final class EloquentScopeRepository implements ScopeRepository
{
    public function schools(?int $schoolId): array
    {
        return School::query()->when($schoolId !== null, fn ($q) => $q->whereKey($schoolId))
            ->orderBy('sort_order')->orderBy('name_ar')
            ->get()->mapWithKeys(fn (School $school) => [$school->id => $school->name_ar ?: $school->name])->all();
    }

    public function calendars(array $schoolIds): array
    {
        $years = AcademicYear::ownedBySchoolOrPlatform($schoolIds)
            ->where('is_current', true)->whereNotNull('start_date')->whereNotNull('end_date')->orderByDesc('id')->toBase()->get()->groupBy('school_id');
        $terms = DB::table('academic_terms as term')
            ->join('academic_years as year', 'year.id', '=', 'term.academic_year_id')
            ->where(fn ($owner) => $owner->whereIn('year.school_id', $schoolIds)
                ->when(PlatformCalendar::enabled(), fn ($q) => $q->orWhereNull('year.school_id')))
            ->where('term.is_current', true)
            ->whereNotNull('term.start_date')->whereNotNull('term.end_date')
            ->orderByDesc('year.is_current')->orderByDesc('term.start_date')->orderByDesc('term.id')
            ->get(['year.school_id', 'term.start_date', 'term.end_date'])->groupBy('school_id');

        $calendars = [];
        foreach ($schoolIds as $id) {
            $calendar = $terms->get($id)?->first() ?? $years->get($id)?->first();
            if ($calendar === null && PlatformCalendar::enabled()) {
                $calendar = $terms->get('')?->first() ?? $years->get('')?->first();
            }
            $calendars[$id] = $calendar ? [$calendar->start_date, $calendar->end_date] : null;
        }

        return $calendars;
    }

    public function placementOptions(array $schoolIds): array
    {
        $sections = DB::table('sections')->whereIn('school_id', $schoolIds)->orderBy('name')->pluck('name', 'id');
        $classes = DB::table('classes')->whereIn('section_id', $sections->keys())
            ->orderBy('name')->get(['id', 'name', 'division', 'section_id']);

        return [
            'section_id' => $sections->map(fn ($name, $id) => ['value' => $id, 'label' => $name])->values()->all(),
            'class_id' => $classes->map(fn ($class) => [
                'value' => $class->id,
                'label' => $class->name.($class->division ? ' - '.$class->division : ''),
                'parent' => $class->section_id,
            ])->all(),
        ];
    }
}
