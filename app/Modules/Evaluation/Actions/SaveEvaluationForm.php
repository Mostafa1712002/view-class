<?php

namespace App\Modules\Evaluation\Actions;

use App\Models\EvaluationForm;
use App\Modules\Evaluation\Enums\FormStatus;
use App\Modules\Evaluation\Enums\FormType;
use App\Modules\Evaluation\Services\AuditTrail;
use App\Modules\Evaluation\Services\SplitAssignments;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Task 2 + Task 3 — create or update an evaluation form, syncing its performance
 * levels according to the form type.
 */
class SaveEvaluationForm
{
    public function __construct(private readonly AuditTrail $audit)
    {
    }

    public function execute(?EvaluationForm $form, array $data, ?int $schoolId, int $userId): EvaluationForm
    {
        return DB::transaction(function () use ($form, $data, $schoolId, $userId) {
            $isNew    = $form === null;
            $settings = (array) ($data['settings'] ?? []);
            $type     = FormType::from($data['type']);
            $sharedMode = (bool) ($data['shared_mode'] ?? false);

            unset($settings['split_evaluators']);
            if ($form) {
                $form = EvaluationForm::query()->lockForUpdate()->findOrFail($form->id);
                if (SplitAssignments::isSplit($form)) {
                    if ($sharedMode && $form->evaluations()->withTrashed()->exists()) {
                        throw ValidationException::withMessages(['shared_mode' => __('evaluation.split.toggle_locked')]);
                    }
                    $settings['split_evaluators'] = !$sharedMode;
                }
            }

            $payload = [
                'title'                    => $data['title'],
                'description'              => $data['description'] ?? null,
                'internal_notes'           => $data['internal_notes'] ?? null,
                'type'                     => $type->value,
                'usage_domain'             => $data['usage_domain'],
                // Phase E (#202): shared_mode — one evaluation per subject, items distributed by responsible_role
                'shared_mode'              => $sharedMode,
                'start_date'               => $data['start_date'] ?? null,
                'close_date'               => $data['close_date'] ?? null,
                'levels_count'             => $type->usesLevels() ? (int) $data['levels_count'] : 0,
                'is_class_visit_only'      => (bool) ($settings['class_visit_only'] ?? false),
                'links_to_job_performance' => (bool) ($settings['links_to_job_performance'] ?? false),
                'settings'                 => $settings,
                'job_perf_settings'        => $this->buildJobPerfSettings($form, $settings),
            ];

            if ($isNew) {
                $payload['school_id']  = $schoolId;
                $payload['created_by'] = $userId;
                $payload['status']     = FormStatus::Draft->value;
                $form = EvaluationForm::create($payload);
                $this->audit->created($form, "إنشاء نموذج تقييم: {$form->title}");
            } else {
                $old = $form->toArray();
                $form->fill($payload)->save();
                $this->audit->updated($form, "تعديل نموذج تقييم: {$form->title}", $old);
            }

            $this->syncLevels($form, $type, $data);

            return $form->refresh();
        });
    }

    /**
     * Build or merge the job_perf_settings JSON payload from the form's settings sub-keys.
     * Preserves any existing keys (e.g. linked_item_id, specific_party) not managed by
     * the basic UI, so additional configuration survives a save round-trip.
     */
    private function buildJobPerfSettings(?EvaluationForm $form, array $settings): array
    {
        $existing = $form?->job_perf_settings ?? [];

        $aggregation = $settings['job_perf_aggregation'] ?? null;
        $countOn     = $settings['job_perf_count_on'] ?? null;
        $weight      = $settings['job_perf_weight'] ?? null;

        $updates = [];

        if ($aggregation !== null) {
            $updates['aggregation'] = in_array($aggregation, ['average', 'last'], true) ? $aggregation : 'average';
        }

        if ($countOn !== null) {
            $updates['count_on'] = in_array($countOn, ['submit', 'approve'], true) ? $countOn : 'submit';
        }

        if ($weight !== null && $weight !== '') {
            $updates['weight'] = max(0, (float) $weight);
        }

        // Merge: new UI values override existing; unknown keys are preserved.
        return array_merge($existing, $updates);
    }

    private function syncLevels(EvaluationForm $form, FormType $type, array $data): void
    {
        if (!$type->usesLevels()) {
            $form->levels()->delete();
            return;
        }

        $existing = $form->levels()->get()->values();
        foreach ($data['level_labels'] as $i => $label) {
            $rank = $i + 1;
            $level = $existing->get($i) ?? $form->levels()->make();
            $level->fill([
                'label'      => $label,
                'value'      => $rank,
                'percentage' => round((float) $data['level_percentages'][$i], 2),
                'sort_order' => $rank,
            ])->save();
        }

        foreach ($existing->slice(count($data['level_labels'])) as $level) {
            $level->delete();
        }
    }
}
