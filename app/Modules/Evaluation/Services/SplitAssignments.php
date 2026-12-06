<?php

namespace App\Modules\Evaluation\Services;

use App\Models\Evaluation;
use App\Models\EvaluationForm;
use App\Models\EvaluationItemAssignment;
use App\Modules\Evaluation\Enums\EvaluationStatus;
use App\Modules\Evaluation\Scoring\Concerns\ReadsSnapshot;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SplitAssignments
{
    use ReadsSnapshot;

    public static function isSplit(?EvaluationForm $form): bool
    {
        return $form && !$form->shared_mode && (bool) $form->setting('split_evaluators');
    }

    public static function isSplitEvaluation(Evaluation $evaluation): bool
    {
        return $evaluation->evaluator_id === null && $evaluation->class_visit_id === null
            && $evaluation->subject_type === 'user' && self::isSplit($evaluation->form);
    }

    public static function onlySplit(Builder $evaluations): Builder
    {
        return $evaluations->whereNull('evaluations.evaluator_id')->whereNull('evaluations.class_visit_id')
            ->where('evaluations.subject_type', 'user')
            ->whereHas('form', fn (Builder $form) => $form->where('shared_mode', false)
                ->where('settings->split_evaluators', true));
    }

    public function forSubject(EvaluationForm $form, int $subjectId): Builder
    {
        return $this->mappedRows($form->id, $subjectId)
            ->whereIn('item_id', $form->items()->where('status', 'active')->reorder()->select('id')->getQuery());
    }

    public function forEvaluation(Evaluation $evaluation): Builder
    {
        $itemIds = array_map('intval', array_column($this->activeItems($evaluation->snapshot?->payload ?? []), 'id'));
        $rows = $this->mappedRows($evaluation->form_id, $evaluation->subject_id)->whereIn('item_id', $itemIds);
        $this->ensureDefaults($evaluation, $rows, $itemIds);

        return $rows;
    }

    public function evaluatorsFor(EvaluationForm $form, int $subjectId): Builder
    {
        return $form->assignments()->getQuery()
            ->whereHas('targets', fn (Builder $query) => $query
                ->where('evaluation_targets.form_id', $form->id)
                ->where('target_type', 'user')
                ->where('evaluation_targets.target_id', $subjectId))
            ->orderBy('id');
    }

    private function mappedRows(int $formId, int $subjectId): Builder
    {
        return EvaluationItemAssignment::query()->where('form_id', $formId)->where('subject_id', $subjectId);
    }

    private function ensureDefaults(Evaluation $evaluation, Builder $rows, array $itemIds): void
    {
        if ($itemIds === [] || (clone $rows)->count() === count($itemIds)) {
            return;
        }

        DB::transaction(function () use ($evaluation, $rows, $itemIds) {
            $form = EvaluationForm::query()->lockForUpdate()->findOrFail($evaluation->form_id);
            $evaluatorId = $this->evaluatorsFor($form, $evaluation->subject_id)->value('evaluator_id');
            if ($evaluatorId === null) {
                return;
            }

            $missing = array_diff($itemIds, (clone $rows)->pluck('item_id')->all());
            $now = now();
            EvaluationItemAssignment::query()->insertOrIgnore(array_map(fn ($itemId) => [
                'form_id' => $form->id,
                'subject_id' => $evaluation->subject_id,
                'item_id' => $itemId,
                'evaluator_id' => $evaluatorId,
                'created_at' => $now,
                'updated_at' => $now,
            ], array_values($missing)));
        });
    }

    /** @return list<array{evaluator_id:int,name:string,item_ids:int[],submitted:bool}> */
    public function parts(Builder $rows, bool $preferArabic = false): array
    {
        return $rows->with('evaluator:id,name,name_ar')->orderBy('id')->get()
            ->groupBy('evaluator_id')
            ->map(function (Collection $rows, $id) use ($preferArabic) {
                $user = $rows->first()->evaluator;

                return [
                    'evaluator_id' => (int) $id,
                    'name' => ($preferArabic ? $user?->name_ar : null) ?: ($user?->name ?? ('#'.$id)),
                    'item_ids' => $rows->pluck('item_id')->map(fn ($itemId) => (int) $itemId)->all(),
                    'submitted' => $rows->every(fn ($row) => $row->submitted_at !== null),
                ];
            })->values()->all();
    }

    /** Preview default assignments for a subject that has no evaluation yet. */
    public function previewParts(EvaluationForm $form, int $subjectId, array $activeItemIds): Collection
    {
        $parts = collect($this->parts($this->forSubject($form, $subjectId)))->keyBy('evaluator_id');
        $missing = array_diff($activeItemIds, $parts->pluck('item_ids')->flatten()->all());
        if ($missing !== []) {
            $evaluatorId = $this->evaluatorsFor($form, $subjectId)->value('evaluator_id');
            if ($evaluatorId !== null) {
                $parts[$evaluatorId] = [
                    'item_ids' => array_merge($parts[$evaluatorId]['item_ids'] ?? [], $missing),
                    'submitted' => false,
                ];
            }
        }

        return $parts;
    }

    public function evaluationsForSubjects(EvaluationForm $form, array $subjectIds): Builder
    {
        return $form->evaluations()->getQuery()->whereNull('class_visit_id')->whereNull('evaluator_id')
            ->where('subject_type', 'user')->whereIn('subject_id', $subjectIds)->with('snapshot');
    }

    /** Filter without joining map rows into the result, so each evaluation appears once. */
    public function filterByEvaluator(Builder $evaluations, int $evaluatorId): Builder
    {
        $splitEvaluations = self::onlySplit(clone $evaluations)->reorder()->with(['form', 'snapshot']);
        $matchingIds = [];
        foreach ($splitEvaluations->lazyById() as $evaluation) {
            if ($this->forEvaluation($evaluation)->where('evaluator_id', $evaluatorId)->exists()) {
                $matchingIds[] = $evaluation->id;
            }
        }

        return $evaluations->where(fn (Builder $q) => $q->where('evaluator_id', $evaluatorId)
            ->orWhereIntegerInRaw('evaluations.id', $matchingIds));
    }

    public function evaluatorName(Evaluation $evaluation, bool $preferArabic = false): ?string
    {
        if (self::isSplitEvaluation($evaluation)) {
            return implode('، ', array_column($this->parts($this->forEvaluation($evaluation), $preferArabic), 'name')) ?: null;
        }

        return ($preferArabic ? $evaluation->evaluator?->name_ar : null) ?: $evaluation->evaluator?->name;
    }

    /** @return int[] */
    public function evaluatorIds(Evaluation $evaluation): array
    {
        if (self::isSplitEvaluation($evaluation)) {
            return $this->forEvaluation($evaluation)->distinct()->pluck('evaluator_id')->map(fn ($id) => (int) $id)->all();
        }

        return $evaluation->evaluator_id === null ? [] : [(int) $evaluation->evaluator_id];
    }

    /** @return array{submitted:int,total:int} */
    public function progress(Evaluation $evaluation): array
    {
        $rows = $this->forEvaluation($evaluation)->toBase()
            ->selectRaw('count(distinct evaluator_id) as total, count(distinct case when submitted_at is null then evaluator_id end) as pending')
            ->first();

        return ['submitted' => (int) $rows->total - (int) $rows->pending, 'total' => (int) $rows->total];
    }

    public function allSubmitted(Evaluation $evaluation): bool
    {
        $progress = $this->progress($evaluation);

        return $progress['total'] > 0 && $progress['submitted'] === $progress['total'];
    }

    /** @return int[] */
    public function writableItemIds(Evaluation $evaluation, int $evaluatorId): array
    {
        $rows = $this->forEvaluation($evaluation)
            ->where('evaluator_id', $evaluatorId)->get(['item_id', 'submitted_at']);

        if ($rows->isEmpty()) {
            throw ValidationException::withMessages(['items' => __('evaluation.execute.errors.not_yours')]);
        }

        $ids = $rows->whereNull('submitted_at')->pluck('item_id')->map(fn ($id) => (int) $id)->all();
        if ($ids === [] || !in_array($evaluation->status, [EvaluationStatus::Draft, EvaluationStatus::NeedsReview], true)) {
            throw ValidationException::withMessages(['items' => __('evaluation.split.part_locked')]);
        }

        return $ids;
    }

    /** @return int[] Evaluators whose parts were reopened. */
    public function resetParts(Evaluation $evaluation): array
    {
        $rows = $this->forEvaluation($evaluation);
        $evaluatorIds = (clone $rows)->distinct()->pluck('evaluator_id')->all();
        $rows->update(['submitted_at' => null]);
        $evaluation->responses()->update([
            'item_status' => 'draft', 'submitted_at' => null,
            'approved_by' => null, 'approved_at' => null, 'reject_reason' => null,
        ]);

        return $evaluatorIds;
    }
}
