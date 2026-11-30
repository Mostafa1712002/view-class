<?php

namespace App\Modules\ViewClassSync\Support;

use App\Modules\Promotion\Support\StandardGrades;

/**
 * Maps a source grade name to the local grade fields.
 *
 *  - Standard Saudi grade («الثالث الثانوي») → StandardGrades ordinal 1–12, standard name.
 *  - International «الثاني دولي» → ordinal N (grade N), source name kept.
 *  - Kindergarten «الأول رياض الأطفال» → no ordinal; classes.grade_level KG1 −2, KG2 −1, KG3 0
 *    (distinct per KG grade for the student subject filter, and ordered before grade 1).
 */
final class GradeMap
{
    private const ORDINALS = [
        'الأول' => 1, 'الاول' => 1, 'الثاني' => 2, 'الثالث' => 3, 'الرابع' => 4,
        'الخامس' => 5, 'السادس' => 6, 'السابع' => 7, 'الثامن' => 8, 'التاسع' => 9,
    ];

    /** @return array{name:string,grade_number:?int,grade_level:int,level:string}|null */
    public static function resolve(string $sourceName): ?array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $sourceName) ?? $sourceName);

        foreach (StandardGrades::all() as $ordinal => $g) {
            if ($name === $g['label'] || $name === $g['name']) {
                return ['name' => $g['name'], 'grade_number' => $ordinal, 'grade_level' => $ordinal, 'level' => $g['level']];
            }
        }

        [$word, $rest] = array_pad(explode(' ', $name, 2), 2, '');
        $n = self::ORDINALS[$word] ?? null;
        if ($n && $rest === 'دولي' && StandardGrades::has($n)) {
            return ['name' => $name, 'grade_number' => $n, 'grade_level' => $n, 'level' => StandardGrades::level($n)];
        }
        if ($n && $n <= 3 && in_array($rest, ['رياض الأطفال', 'رياض الاطفال'], true)) {
            return ['name' => $name, 'grade_number' => null, 'grade_level' => $n - 3, 'level' => 'primary'];
        }

        return null;
    }
}
