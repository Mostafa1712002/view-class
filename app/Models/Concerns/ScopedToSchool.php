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
        $user = auth()->user();
        $assigned = $user && $user->isTeacher() && ! $user->isSchoolAdmin() && ! $user->isSuperAdmin()
            ? $this->teacherAssignmentIds($user->id)
            : null;

        if ($assigned === null) {
            return $this->applyActiveSchool($query);
        }

        // A teacher who also teaches in a sibling school keeps the rows they are assigned to there.
        return $query->where(fn (Builder $q) => $this->applyActiveSchool($q)
            ->orWhereIn($q->qualifyColumn($this->getKeyName()), $assigned));
    }

    protected function applyActiveSchool(Builder $query): Builder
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

    /** Ids a teacher is directly assigned to (subquery), or null when the model has no such link. */
    protected function teacherAssignmentIds(int $userId)
    {
        return null;
    }
}
