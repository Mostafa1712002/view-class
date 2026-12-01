<?php

namespace App\Modules\QuestionBanks\Actions;

use App\Models\BankQuestion;
use App\Models\QuestionImportBatch;
use App\Models\QuestionImportError;
use App\Modules\QuestionBanks\Support\QuestionBankClassification;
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
        $skillsByWeek = $classification->skills($weeks)->groupBy('week_id');

        foreach ($previewRows as $pr) {
            $invalid = ($pr['status'] ?? '') === 'invalid';
            $weekId = $pr['week_id'] ?? null;
            $skillId = $pr['skill_id'] ?? null;
            $contentType = $pr['question_content_type'] ?? 'text';
            $errors = $invalid ? ($pr['errors'] ?? []) : ParseQuestionsExcel::contentErrors($contentType, $pr['question_text'] ?? null);

            if (! $invalid && $weekId !== null && ! $weeks->contains('id', $weekId)) {
                $errors[] = __('question_import.validation.invalid_week', ['value' => $pr['week'] ?? $weekId]);
            }
            if (! $invalid && $skillId !== null && ! $skillsByWeek->get($weekId, collect())->contains('id', $skillId)) {
                $errors[] = __('questions.errors.skill_week_mismatch');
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

            try {
                DB::transaction(function () use ($pr, $batch, $weekId, $skillId, $contentType) {
                    BankQuestion::create([
                        'question_bank_id'      => $batch->question_bank_id,
                        'question_code'         => $pr['question_code'] ?? null,
                        'question_content_type' => $contentType,
                        'week_id'               => $weekId,
                        'skill_id'              => $skillId,
                        'type'                  => $pr['question_type'] ?? 'mcq',
                        'body_ar'               => $pr['question_text'] ?? '',
                        'answer_data'           => $pr['answer_data'] ?? null,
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
                $failed++;
                QuestionImportError::create([
                    'import_batch_id' => $batch->id,
                    'row_number'      => $pr['rowNumber'] ?? 0,
                    'errors'          => [$e->getMessage()],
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
