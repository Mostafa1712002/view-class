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

            $attributes = request()->attributes;
            if ($attributes->has('active_school.default')) {
                return $attributes->get('active_school.default');
            }

            $schools = app(ScopeRepository::class)->schoolsFor(
                $user,
                session('scope.company_id'),
                (int) session('scope.compound_id') ?: null,
            );
            $schoolId = $schools[0]['id'] ?? School::orderBy('sort_order')->orderBy('name_ar')->value('id');
            $attributes->set('active_school.default', $schoolId);

            return $schoolId;
        }

        $selected = session('scope.school_id');
        if ($selected && in_array((int) $selected, $user->managedSchoolIds(), true)) {
            return (int) $selected;
        }

        if ($user->isCompanyManager() || $user->isComplexManager()) {
            return $user->managedSchoolIds()[0] ?? null;
        }

        return $user->school_id ?? ($user->managedSchoolIds()[0] ?? null);
    }

    public static function seesAllSchools(): bool
    {
        return (auth()->user()?->isSuperAdmin() ?? false) && self::id() === null;
    }
}
