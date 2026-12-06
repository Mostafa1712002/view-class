<?php

namespace App\Support;

use App\Models\Subject;

final class SubjectKey
{
    public static function normalize(string $name): string
    {
        $name = preg_replace('/[\x{0610}-\x{061A}\x{0640}\x{064B}-\x{065F}\x{0670}]|(?=\p{Arabic})\p{M}/u', '', $name);
        $name = strtr($name, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه']);
        $words = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY);
        $words = array_diff($words, ['اللغه', 'ماده']);

        $name = trim(implode(' ', array_map(fn ($word) => preg_replace(['/^ال/u', '/يه$/u'], ['', 'ي'], $word), $words)));

        return $name;
    }

    public static function crossSchoolKey(?Subject $subject): string
    {
        if ($subject?->master_subject_id !== null) {
            return 'm'.$subject->master_subject_id;
        }

        return $subject ? 's'.$subject->id : '';
    }
}
