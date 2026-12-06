<?php

namespace App\Modules\Evaluation\Scoring;

use App\Models\Evaluation;
use App\Modules\Evaluation\Enums\FormType;
use App\Modules\Evaluation\Scoring\Concerns\ReadsSnapshot;

/** Rubrics score each indicator on new snapshots and each criterion on legacy snapshots. */
final class RubricScorer implements ScoringStrategy
{
    use ReadsSnapshot;

    public function score(Evaluation $evaluation, array $snapshotPayload): ScoreResult
    {
        $ratios = $this->levelRatios($snapshotPayload, FormType::Rubric);
        $ranks = array_flip(array_keys($ratios));
        $itemResponses = $this->responsesByItem($evaluation);
        $indicatorResponses = $this->responsesByIndicator($evaluation);
        $total = 0.0;
        $max = 0.0;
        $breakdown = [];

        foreach ($this->activeItems($snapshotPayload) as $item) {
            $itemId = (int) $item['id'];
            $weight = (float) ($item['weight'] ?? 0);

            if ($this->usesRubricIndicators($snapshotPayload, $item)) {
                [$earned, $indicators] = $this->levelIndicatorScores($item, $indicatorResponses, $ratios, true);
                $details = ['indicator_count' => count($indicators), 'indicators' => $indicators];
            } else {
                $levelId = $itemResponses[$itemId]->level_id ?? null;
                $ratio = $levelId !== null ? ($ratios[$levelId] ?? null) : null;
                $earned = round($weight * ($ratio ?? 0), 2);
                $details = [
                    'chosen_level_id'  => $levelId !== null ? (int) $levelId : null,
                    'level_rank'       => isset($ranks[$levelId]) ? $ranks[$levelId] + 1 : null,
                    'level_count'      => count($ratios),
                    'level_percentage' => $ratio !== null ? $ratio * 100 : null,
                ];
            }

            $total += $earned;
            $max += $weight;
            $breakdown[] = [
                'item_id'   => $itemId,
                'item_name' => $item['name'] ?? null,
                'weight'    => round($weight, 2),
                'earned'    => $earned,
                'max'       => round($weight, 2),
            ] + $details;
        }

        return ScoreResult::make($total, $max, $breakdown);
    }
}
