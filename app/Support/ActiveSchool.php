<?php

namespace App\Support;

final class ActiveSchool
{
    public static function id(): ?int
    {
        $user = auth()->user();
        if (! $user) {
            return null;
        }

        if ($user->isSuperAdmin()) {
            $selected = session('scope.school_id', session('admin.scope.school_id', $user->school_id));

            return (int) $selected ?: null;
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
