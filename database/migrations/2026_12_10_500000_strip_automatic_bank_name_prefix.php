<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Banks used to be named «بنك أسئلة» + subject automatically; the name is now the subject alone.
 * Only a name that is exactly prefix + the bank's own subject (a copy keeps its suffix) is changed, so typed names stay.
 */
return new class extends Migration
{
    private const AUTOMATIC = [
        'name_ar' => ['name', 'بنك أسئلة ', ' — نسخة'],
        'name_en' => ['name_en', 'Question Bank — ', ' — copy'],
    ];

    public function up(): void
    {
        $banks = DB::table('question_banks')
            ->join('question_bank_subjects', 'question_bank_subjects.question_bank_id', '=', 'question_banks.id')
            ->join('subjects', 'subjects.id', '=', 'question_bank_subjects.subject_id')
            ->whereNull('question_banks.deleted_at')
            ->get(['question_banks.id', 'question_banks.name_ar', 'question_banks.name_en as bank_name_en', 'subjects.name', 'subjects.name_en']);

        foreach ($banks as $bank) {
            foreach (self::AUTOMATIC as $column => [$subjectColumn, $prefix, $copySuffix]) {
                $current = $column === 'name_ar' ? $bank->name_ar : $bank->bank_name_en;
                $automatic = $prefix.$bank->{$subjectColumn};
                if ($bank->{$subjectColumn} && in_array($current, [$automatic, $automatic.$copySuffix], true)) {
                    DB::table('question_banks')->where('id', $bank->id)->update([$column => mb_substr($current, mb_strlen($prefix))]);
                }
            }
        }
    }

    public function down(): void
    {
        // The pre-migration backup restores the old names.
    }
};
