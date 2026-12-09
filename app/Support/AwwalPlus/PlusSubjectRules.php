<?php

namespace App\Support\AwwalPlus;

final class PlusSubjectRules
{
    public static function isSpecial(?string $type): bool
    {
        $type = strtolower(trim((string) $type));

        return in_array($type, ['nafis', 'tahsili', 'qiyas', 'ql', 'qq'], true) || str_starts_with($type, 'islamic');
    }

    public static function normalizeName(string $name): string
    {
        $name = strtr(preg_replace('/[\p{M}ـ]/u', '', $name), [
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه',
        ]);

        return trim(preg_replace('/\s+/u', ' ', $name));
    }
}
