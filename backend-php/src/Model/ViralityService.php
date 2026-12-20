<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Application logic around the two trained heads:
 *
 *  - reach: original target (top 25 % viral_coefficient across all posts) -
 *           in this data almost entirely explained by audience size;
 *  - rav:   Reach-Adjusted Virality (novel target) - top 25 % among comparable
 *           posts (same platform, follower decile and measurement window).
 *
 * The models themselves run in ml-service; everything else (feature
 * engineering, isotonic calibration, thresholds, explanations, the
 * evidence-gated planner) happens here.
 */
final class ViralityService
{
    public const DISCLAIMER = 'Research prototype. Probabilities are calibrated on held-out accounts '
        . 'from one public dataset and are not a guarantee of real-world reach.';

    /** @var array<string, IsotonicCalibrator> */
    private array $calibrators = [];

    public function __construct(
        private readonly ModelCard $card,
        private readonly ScoringClient $models,
        private readonly FeatureBuilder $features = new FeatureBuilder(),
    ) {
        foreach ($card->headNames() as $head) {
            $this->calibrators[$head] = $card->calibrator($head);
        }
    }

    public function card(): ModelCard
    {
        return $this->card;
    }

    /**
     * Calibrated probabilities for many raw records.
     *
     * @param list<array<string, mixed>> $records
     * @return array{raw: list<float>, calibrated: list<float>}
     */
    public function scoreRecords(array $records, string $head): array
    {
        $raw = $this->models->score([$head], $this->features->rows($records))[$head];
        return ['raw' => $raw, 'calibrated' => $this->calibrators[$head]->many($raw)];
    }

    /**
     * Both heads + audience percentile + SHAP explanation for one validated record.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public function predict(array $record, bool $withExplanation = true): array
    {
        $row = $this->features->row($record);
        $heads = $this->card->headNames();
        $raw = $this->models->score($heads, [$row]);
        $result = [];
        foreach ($heads as $head) {
            $meta = $this->card->head($head);
            $p = ($this->calibrators[$head])($raw[$head][0]);
            $threshold = $this->card->threshold($head);
            $prediction = $p >= $threshold ? 1 : 0;
            $baseRate = (float) $meta['base_rate'];
            /** @var list<string> $labels */
            $labels = $meta['labels'];
            $result[$head] = [
                'probability' => $p,
                'raw_score' => $raw[$head][0],
                'threshold' => $threshold,
                'prediction' => $prediction,
                'label' => $labels[$prediction],
                'base_rate' => $baseRate,
                'lift' => $baseRate != 0.0 ? $p / $baseRate : null,
            ];
        }
        $result['audience_percentile'] = $this->audiencePercentile((float) $record['followers']);
        if ($withExplanation) {
            $shap = $this->models->shap(['rav', 'reach'], $row);
            $result['explanation'] = [
                'rav' => $this->explanation($row, $shap['rav']),
                'reach' => $this->explanation($row, $shap['reach']),
            ];
        }
        $result['disclaimer'] = self::DISCLAIMER;
        return $result;
    }

    /** Share of training accounts with at most this many followers (0-100). */
    public function audiencePercentile(float $followers): float
    {
        $q = $this->card->followerQuantiles();
        $count = 0;
        foreach ($q as $v) {
            if ($v <= $followers) {
                $count++;
            }
        }
        return $count / count($q) * 100;
    }

    /**
     * Top SHAP contributions with friendly labels and display values.
     *
     * @param list<string|float> $row
     * @param list<float> $contributions
     * @return list<array{feature: string, label: string, value: string|float, contribution: float}>
     */
    public function explanation(array $row, array $contributions, int $top = 6): array
    {
        $items = [];
        foreach (Features::MODEL as $i => $feature) {
            $shown = $row[$i];
            if ($feature === 'day_of_week') {
                $shown = Features::dayName((string) $shown);
            } elseif (is_float($shown)) {
                $shown = abs($shown) >= 1 ? round($shown, 2) : round($shown, 3);
            }
            $items[] = ['feature' => $feature, 'label' => Features::FRIENDLY[$feature],
                'value' => $shown, 'contribution' => $contributions[$i]];
        }
        usort($items, static fn (array $a, array $b): int => abs($b['contribution']) <=> abs($a['contribution']));
        return array_slice($items, 0, $top);
    }

    /**
     * Evidence-gated posting planner.
     *
     * Only levers whose effect on the RAV label is statistically supported in
     * the training data (chi-square, Bonferroni; see the card's lever_evidence)
     * may be changed. The model's optimum over *all* levers mostly exploits
     * noise (optimizer's curse), so it is returned separately as
     * "ungated_optimum" and never recommended.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public function plan(array $record, string $head = 'rav', int $top = 3): array
    {
        $base = [];
        foreach (Features::INPUT as $f) {
            $base[$f] = $f === 'day_of_week' ? (string) $record[$f] : $record[$f];
        }
        $evidence = $this->card->leverEvidence();
        $allLevers = array_keys(Features::CONTROLLABLE);
        $supported = array_values(array_filter($allLevers,
            static fn (string $n): bool => (bool) ($evidence[$n]['supported'] ?? false)));

        // One batch for the model: current post, gated grid, full grid, per-lever sweeps.
        $gatedGrid = $supported === [] ? [] : $this->grid($supported);
        $fullGrid = $this->grid($allLevers);
        $records = [$base];
        foreach ([$gatedGrid, $fullGrid] as $grid) {
            foreach ($grid as $combo) {
                $records[] = array_merge($base, $combo);
            }
        }
        foreach (Features::CONTROLLABLE as $lever => $options) {
            foreach ($options as $o) {
                $records[] = array_merge($base, [$lever => $o]);
            }
        }
        $scores = $this->scoreRecords($records, $head)['calibrated'];
        $current = $scores[0];
        $offset = 1;
        $gatedScores = array_slice($scores, $offset, count($gatedGrid));
        $offset += count($gatedGrid);
        $fullScores = array_slice($scores, $offset, count($fullGrid));
        $offset += count($fullGrid);

        $plans = $supported === [] ? [] : $this->best($base, $gatedGrid, $gatedScores, $top);
        foreach ($plans as &$plan) {
            $plan['gain'] = $plan['probability'] - $current;
        }
        unset($plan);
        $ungated = $this->best($base, $fullGrid, $fullScores, 1)[0];
        $ungated['gain'] = $ungated['probability'] - $current;

        $levers = [];
        foreach (Features::CONTROLLABLE as $lever => $options) {
            $model = [];
            foreach ($options as $o) {
                $model[] = ['option' => $lever === 'day_of_week' ? Features::dayName($o) : $o,
                    'probability' => $scores[$offset++]];
            }
            $ev = $evidence[$lever] ?? [];
            $levers[$lever] = [
                'supported' => (bool) ($ev['supported'] ?? false),
                'p_value' => $ev['p_value'] ?? null,
                'model' => $model,
                'observed' => $ev['options'] ?? [],
            ];
        }
        return ['head' => $head, 'current' => $current, 'supported_levers' => $supported,
            'plans' => $plans, 'ungated_optimum' => $ungated, 'levers' => $levers,
            'verdict' => $supported === [] ? 'no_supported_lever' : 'supported'];
    }

    /**
     * Cartesian product of lever options, in itertools.product order.
     *
     * @param list<string> $levers
     * @return list<array<string, int|string>>
     */
    private function grid(array $levers): array
    {
        $combos = [[]];
        foreach ($levers as $lever) {
            $next = [];
            foreach ($combos as $combo) {
                foreach (Features::CONTROLLABLE[$lever] as $option) {
                    $next[] = $combo + [$lever => $option];
                }
            }
            $combos = $next;
        }
        return $combos;
    }

    /**
     * Highest-probability distinct settings (stable descending sort).
     *
     * @param array<string, mixed> $base
     * @param list<array<string, int|string>> $grid
     * @param list<float> $scores
     * @return list<array{settings: array<string, mixed>, probability: float}>
     */
    private function best(array $base, array $grid, array $scores, int $top): array
    {
        $order = array_keys($scores);
        usort($order, static fn (int $a, int $b): int => [$scores[$b], $a] <=> [$scores[$a], $b]);
        $plans = [];
        $seen = [];
        foreach ($order as $i) {
            $settings = [];
            foreach (array_keys(Features::CONTROLLABLE) as $lever) {
                $settings[$lever] = $grid[$i][$lever] ?? $base[$lever];
            }
            $settings['day_of_week'] = (string) $settings['day_of_week'];
            $key = json_encode($settings);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $settings['day_name'] = Features::dayName($settings['day_of_week']);
            $plans[] = ['settings' => $settings, 'probability' => $scores[$i]];
            if (count($plans) === $top) {
                break;
            }
        }
        return $plans;
    }
}
