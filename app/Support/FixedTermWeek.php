<?php

namespace App\Support;

final class FixedTermWeek
{
    public static function enabled(): bool
    {
        return (bool) config('academic_calendar.fixed_terms_weeks');
    }

    public static function terms(): array
    {
        return [1 => 'الفصل الدراسي الأول', 2 => 'الفصل الدراسي الثاني'];
    }

    public static function termLabel(?int $number): ?string
    {
        return $number === 3 ? 'الفصل الدراسي الثالث' : (self::terms()[$number] ?? null);
    }

    public static function weeks(): array
    {
        $numbers = range(1, 19);

        return array_combine($numbers, array_map(self::weekLabel(...), $numbers));
    }

    public static function weekLabel(?int $number): ?string
    {
        return $number >= 1 && $number <= 19 ? 'الأسبوع '.$number : null;
    }

    public static function termNumberFromName(?string $name, ?int $sortOrder): ?int
    {
        $name = mb_strtolower(strtr(
            preg_replace('/[\p{M}ـ]/u', '', $name ?? ''),
            ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي']
        ));

        return match (true) {
            str_contains($name, 'اول'), str_contains($name, 'first') => 1,
            str_contains($name, 'ثاني'), str_contains($name, 'second') => 2,
            str_contains($name, 'ثالث'), str_contains($name, 'third') => 3,
            default => $sortOrder >= 1 && $sortOrder <= 3 ? $sortOrder : null,
        };
    }

    public static function weekNumberFromRow(?string $name, ?int $sortOrder): ?int
    {
        if (self::weekLabel($sortOrder) !== null) {
            return $sortOrder;
        }

        $name = strtr($name ?? '', [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
        if (preg_match('/[0-9]+/', $name, $match)) {
            $number = (int) $match[0];

            return self::weekLabel($number) === null ? null : $number;
        }

        return null;
    }
}
