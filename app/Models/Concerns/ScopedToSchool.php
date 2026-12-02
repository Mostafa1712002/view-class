<?php

namespace App\Models\Concerns;

use App\Support\ActiveSchool;
use Illuminate\Database\Eloquent\Builder;

trait ScopedToSchool
{
    public function scopeForSchool(Builder $query, ?int $schoolId): Builder
    {
        return $schoolId === null ? $query : $this->applySchoolFilter($query, [$schoolId]);
    }

    public function scopeForActiveSchool(Builder $query): Builder
    {
        $schoolId = ActiveSchool::id();
        if ($schoolId !== null || ActiveSchool::seesAllSchools()) {
            return $this->scopeForSchool($query, $schoolId);
        }

        $schoolIds = auth()->user()?->managedSchoolIds() ?? [];

        return $schoolIds === [] ? $query->whereRaw('1=0') : $this->applySchoolFilter($query, $schoolIds);
    }

    protected function applySchoolFilter(Builder $query, array $schoolIds): Builder
    {
        return $query->whereIn($query->qualifyColumn('school_id'), $schoolIds);
    }
}
