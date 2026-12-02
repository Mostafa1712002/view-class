<?php

namespace App\Support;

use App\Models\School;
use App\Modules\Scope\Repositories\Contracts\ScopeRepository;

final class ActiveSchool
{
    public static function id(): ?int
    {
        $user = auth()->user();
        if (! $user) {
            return null;
        }

        if ($user->isSuperAdmin()) {
            $selected = (int) (session('scope.school_id') ?: session('admin.scope.school_id') ?: $user->school_id);
            if ($selected) {
                return $selected;
            }

            $schools = app(ScopeRepository::class)->schoolsFor(
                $user,
                session('scope.company_id'),
                (int) session('scope.compound_id') ?: null,
            );
            $schoolId = $schools[0]['id'] ?? School::orderBy('sort_order')->orderBy('name_ar')->value('id');
            if ($schoolId !== null && request()->hasSession()) {
                session()->put('scope.school_id', $schoolId);
            }

            return $schoolId;
        }

        $selected = session('scope.school_id');
        if ($selected && in_array((int) $selected, $user->managedSchoolIds(), true)) {
            return (int) $selected;
        }

        return $user->school_id;
    }

    public static function seesAllSchools(): bool
    {
        return (auth()->user()?->isSuperAdmin() ?? false) && self::id() === null;
    }
}
