<?php

namespace App\Modules\QuestionBanks\Actions;

use App\Models\BankQuestion;
use App\Models\QuestionImportBatch;
use App\Models\QuestionImportError;
use App\Modules\QuestionBanks\Support\QuestionBankClassification;
use App\Support\FixedTermWeek;
use App\Support\RichText;
use Illuminate\Support\Facades\DB;

/**
 * Applies parsed + validated preview rows to bank_questions.
 *
 * Invalid rows are skipped (counted as failed).
 * Each valid row is wrapped in its own DB::transaction so a single
 * row failure does not roll back the whole import.
 *
 * Returns a plain result value object.
 */
final class ImportQuestionsAction
{
    /**
     * @param  array<int, array<string, mixed>>  $previewRows
     */
    public function executeFromPreview(array $previewRows, QuestionImportBatch $batch, ?int $schoolId = null): object
    {
        $imported = 0;
        $failed   = 0;
        $classification = new QuestionBankClassification($batch->bank, $schoolId);
        $weeks = $classification->weeks();
        $weekField = QuestionBankClassification::weekField();
        $skillsByWeek = $classification->skills($weeks)->groupBy($weekField);

        foreach ($previewRows as $pr) {
            $invalid = ($pr['status'] ?? '') !== 'valid';
            $weekId = $pr[$weekField] ?? null;
            $skillId = $pr['skill_id'] ?? null;
            $contentType = $pr['question_content_type'] ?? 'text';
            $errors = $pr['errors'] ?? [];
            $answer = $pr['answer_data'] ?? null;

            if (! $invalid) {
                if (! in_array($contentType, ['text', 'image', 'mixed'], true)) {
                    $errors[] = __('question_import.validation.invalid_content_type', ['value' => $contentType]);
                } elseif ($contentType !== 'text') {
                    $errors[] = __('question_import.validation.image_unsupported');
                }
                if ($contentType !== 'image' && trim($pr['question_text'] ?? '') === '') {
                    $errors[] = __('question_import.validation.required', [
                        'column' => __('question_import.columns.question_text', [], 'ar'),
                        'accepted' => __('question_import.validation.accepted.text'),
                    ]);
                }
                if (in_array($pr['question_type'] ?? 'mcq', ['mcq', 'true_false'], true)
                    && ($answer['correct'] ?? null) === null) {
                    $errors[] = __('question_import.validation.save_failed');
                }
            }

            $datedWeek = FixedTermWeek::enabled() && isset($pr['week_id']);
            if (! $invalid && ($datedWeek || ($weekId !== null && ! $weeks->contains('id', $weekId)))) {
                $accepted = FixedTermWeek::enabled() ? 'fixed_week' : 'week';
                $errors[] = __('question_import.validation.not_accepted', [
                    'column' => __('question_import.columns.week', [], 'ar'),
                    'value' => $pr['week'] ?? $weekId ?? $pr['week_id'],
                    'accepted' => __("question_import.validation.accepted.$accepted"),
                ]);
            }
            $matchingSkills = $skillsByWeek->get($weekId, collect());
            if (FixedTermWeek::enabled() && $weekId !== null) {
                $matchingSkills = $matchingSkills->concat($skillsByWeek->get('', collect()));
            }
            if (! $invalid && $skillId !== null && ! $matchingSkills->contains('id', $skillId)) {
                $errors[] = __('question_import.validation.not_accepted', [
                    'column' => __('question_import.columns.skill', [], 'ar'),
                    'value' => $pr['skill'] ?? $skillId,
                    'accepted' => __('question_import.validation.accepted.skill'),
                ]);
            }
            if ($invalid || $errors !== []) {
                $failed++;
                // Write to question_import_errors
                QuestionImportError::create([
                    'import_batch_id' => $batch->id,
                    'row_number'      => $pr['rowNumber'] ?? 0,
                    'errors'          => $errors,
                    'raw'             => $this->safeRaw($pr),
                ]);
                continue;
            }

            if (isset($answer['options'])) {
                $answer['options'] = array_map(RichText::fromPlain(...), $answer['options']);
            }

            try {
                DB::transaction(function () use ($pr, $batch, $weekField, $weekId, $skillId, $contentType, $answer) {
                    BankQuestion::create([
                        'question_bank_id'      => $batch->question_bank_id,
                        'question_code'         => $pr['question_code'] ?? null,
                        'question_content_type' => $contentType,
                        $weekField              => $weekId,
                        'skill_id'              => $skillId,
                        'type'                  => $pr['question_type'] ?? 'mcq',
                        'body_ar'               => RichText::fromPlain($pr['question_text'] ?? null),
                        'answer_data'           => $answer,
                        'difficulty'            => $pr['difficulty'] ?? 1,
                        'points'                => 1,
                        'explanation'           => $pr['explanation'] ?? null,
                        'source'                => 'imported',
                        'imported_by'           => $batch->created_by,
                        'import_batch_id'       => $batch->id,
                        'status'                => 'draft',
                        'created_by'            => $batch->created_by,
                    ]);
                });
                $imported++;
            } catch (\Throwable $e) {
                report($e);
                $failed++;
                QuestionImportError::create([
                    'import_batch_id' => $batch->id,
                    'row_number'      => $pr['rowNumber'] ?? 0,
                    'errors'          => [__('question_import.validation.save_failed')],
                    'raw'             => $this->safeRaw($pr),
                ]);
            }
        }

        // Update batch counters
        $batch->update([
            'status'        => 'completed',
            'total_rows'    => count($previewRows),
            'imported_rows' => $imported,
            'failed_rows'   => $failed,
        ]);

        return (object) [
            'total'    => count($previewRows),
            'imported' => $imported,
            'failed'   => $failed,
            'status'   => 'completed',
        ];
    }

    /** Strip large/sensitive keys before storing as raw in error table. */
    private function safeRaw(array $pr): array
    {
        $skip = ['answer_data', 'errors', 'status'];
        $out  = [];
        foreach ($pr as $k => $v) {
            if (! in_array($k, $skip, true)) {
                $out[$k] = $v;
            }
        }

        return $out;
    }
}
