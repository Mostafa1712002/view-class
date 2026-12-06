<?php

namespace App\Modules\Evaluation\Scoring;

use App\Models\Evaluation;
use App\Modules\Evaluation\Enums\FormType;
use App\Modules\Evaluation\Scoring\Concerns\ReadsSnapshot;

/** Each rated indicator earns its share of the criterion scaled by the chosen level. */
final class RatingScaleScorer implements ScoringStrategy
{
    use ReadsSnapshot;

    public function score(Evaluation $evaluation, array $snapshotPayload): ScoreResult
    {
        $ratios = $this->levelRatios($snapshotPayload, FormType::RatingScale);
        $responses = $this->responsesByIndicator($evaluation);
        $manual = !empty($snapshotPayload['form']['manual_level_percentages']);
        $total = 0.0;
        $max = 0.0;
        $breakdown = [];

        foreach ($this->activeItems($snapshotPayload) as $item) {
            $weight = (float) ($item['weight'] ?? 0);
            [$earned, $indicators] = $this->levelIndicatorScores($item, $responses, $ratios, $manual);

            $total += $earned;
            $max += $weight;
            $breakdown[] = [
                'item_id'         => (int) $item['id'],
                'item_name'       => $item['name'] ?? null,
                'weight'          => round($weight, 2),
                'earned'          => $earned,
                'max'             => round($weight, 2),
                'indicator_count' => count($indicators),
                'indicators'      => $indicators,
            ];
        }

        return ScoreResult::make($total, $max, $breakdown);
    }
}
