<?php

namespace App\Modules\Evaluation\Scoring\Concerns;

use App\Models\Evaluation;
use App\Modules\Evaluation\Enums\FormType;

/**
 * Shared helpers for the scoring strategies: pulling active items out of the
 * frozen snapshot payload and keying the evaluator's responses for O(1) lookup.
 */
trait ReadsSnapshot
{
    /**
     * Active items from the snapshot. Items frozen with status === 'disabled'
     * are excluded from BOTH earned and max so they neither contribute nor
     * inflate the denominator.
     *
     * @param  array<string,mixed> $payload
     * @return array<int,array<string,mixed>>
     */
    protected function activeItems(array $payload): array
    {
        $items = $payload['items'] ?? [];

        return array_values(array_filter(
            is_array($items) ? $items : [],
            fn ($item) => is_array($item) && ($item['status'] ?? 'active') !== 'disabled'
        ));
    }

    /**
     * Active indicators of an item (status !== 'disabled').
     *
     * @param  array<string,mixed> $item
     * @return array<int,array<string,mixed>>
     */
    protected function activeIndicators(array $item): array
    {
        $indicators = $item['indicators'] ?? [];

        return array_values(array_filter(
            is_array($indicators) ? $indicators : [],
            fn ($ind) => is_array($ind) && ($ind['status'] ?? 'active') !== 'disabled'
        ));
    }

    protected function usesRubricIndicators(array $payload, array $item): bool
    {
        return !empty($payload['form']['manual_level_percentages']) && $this->activeIndicators($item) !== [];
    }

    protected function orderedLevels(array $payload): array
    {
        $levels = $payload['levels'] ?? [];
        $levels = array_filter(is_array($levels) ? $levels : [], fn ($level) => is_array($level) && isset($level['id']));
        usort($levels, fn ($a, $b) => (int) ($a['sort_order'] ?? 0) <=> (int) ($b['sort_order'] ?? 0));

        return $levels;
    }

    /** Score multipliers keyed by level ID. */
    protected function levelRatios(array $payload, FormType $type): array
    {
        $levels = $this->orderedLevels($payload);
        $count = count($levels);
        $maxValue = $count > 0 ? max(array_column($levels, 'value') ?: [0]) : 0;
        $manual = !empty($payload['form']['manual_level_percentages']);
        $ratios = [];

        foreach ($levels as $i => $level) {
            $legacyRatio = $type === FormType::Rubric
                ? ($i + 1) / $count
                : ($maxValue > 0 ? (float) ($level['value'] ?? 0) / $maxValue : 0);

            // Older snapshots also stored the rounded automatic percentage. Use
            // the original ratio for those snapshots so rescoring stays exact.
            $ratios[(int) $level['id']] = $manual && isset($level['percentage'])
                ? (float) $level['percentage'] / 100
                : $legacyRatio;
        }

        return $ratios;
    }

    /** Use equal shares only when the criterion has no positive indicator weights. */
    protected function indicatorWeights(array $item): array
    {
        $weights = [];
        foreach ($this->activeIndicators($item) as $indicator) {
            $weights[(int) $indicator['id']] = (float) ($indicator['weight'] ?? 0);
        }

        if ($weights !== [] && max($weights) <= 0) {
            return array_fill_keys(array_keys($weights), (float) ($item['weight'] ?? 0) / count($weights));
        }

        return $weights;
    }

    protected function levelIndicatorScores(array $item, array $responses, array $ratios, bool $manual): array
    {
        $details = [];
        $total = 0.0;
        $weights = $this->indicatorWeights($item);
        if (!$manual && $weights !== []) {
            // Legacy snapshots always split the criterion weight equally.
            $weights = array_fill_keys(array_keys($weights), (float) ($item['weight'] ?? 0) / count($weights));
        }
        foreach ($weights as $id => $weight) {
            $levelId = $responses[$id]->level_id ?? null;
            $ratio = $levelId !== null ? ($ratios[$levelId] ?? null) : null;
            $earned = $weight * ($ratio ?? 0);
            // Keep historical rounding for published evaluations using the old formula.
            $total += $manual ? $earned : round($earned, 2);
            $details[] = [
                'indicator_id'     => $id,
                'share'            => round($weight, 2),
                'earned'           => round($earned, 2),
                'chosen_level_id'  => $levelId !== null ? (int) $levelId : null,
                'level_percentage' => $ratio !== null ? $ratio * 100 : null,
            ];
        }

        return [round($total, 2), $details];
    }

    /**
     * The evaluator's responses keyed by item_id, for nodes WITHOUT an indicator
     * (rubric: one response per item).
     *
     * @return array<int,\App\Models\EvaluationResponse>
     */
    protected function responsesByItem(Evaluation $evaluation): array
    {
        $out = [];
        foreach ($evaluation->responses as $response) {
            if ($response->indicator_id === null && $response->item_id !== null) {
                $out[(int) $response->item_id] = $response;
            }
        }

        return $out;
    }

    /**
     * The evaluator's responses keyed by indicator_id (rating scale / checklist:
     * one response per indicator).
     *
     * @return array<int,\App\Models\EvaluationResponse>
     */
    protected function responsesByIndicator(Evaluation $evaluation): array
    {
        $out = [];
        foreach ($evaluation->responses as $response) {
            if ($response->indicator_id !== null) {
                $out[(int) $response->indicator_id] = $response;
            }
        }

        return $out;
    }
}
