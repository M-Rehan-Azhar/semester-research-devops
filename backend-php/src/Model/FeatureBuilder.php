<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Raw validated inputs -> the 19-column model matrix row.
 *
 * Identical rules to the research pipeline (ml-service/model_runtime.prepare_features);
 * tests/Unit/FeatureBuilderTest checks parity against fixtures produced by Python.
 *  - sentiment scores clipped to [0, 1] and renormalised to sum to 1;
 *  - is_weekend derived from day_of_week (5 = Sat, 6 = Sun);
 *  - follower_growth_rate = followers / (account_age_days + 1);
 *  - categoricals as strings, numerics as floats, columns in model order.
 */
final class FeatureBuilder
{
    /**
     * @param array<string, mixed> $record
     * @return list<string|float>
     */
    public function row(array $record): array
    {
        $day = (int) $record['day_of_week'];
        $clip = static fn (string $f): float => min(1.0, max(0.0, self::num($record[$f])));
        $sentiment = ['sentiment_positive' => $clip('sentiment_positive'),
            'sentiment_negative' => $clip('sentiment_negative'),
            'sentiment_neutral' => $clip('sentiment_neutral')];
        $total = ($sentiment['sentiment_positive'] + $sentiment['sentiment_negative']) + $sentiment['sentiment_neutral'];
        if ($total == 0.0) {
            $total = 1.0;
        }
        $row = [];
        foreach (Features::MODEL as $name) {
            $row[] = match (true) {
                $name === 'day_of_week' => (string) $day,
                $name === 'is_weekend' => in_array($day, [5, 6], true) ? 1.0 : 0.0,
                $name === 'follower_growth_rate' => self::num($record['followers']) / (self::num($record['account_age_days']) + 1),
                isset($sentiment[$name]) => $sentiment[$name] / $total,
                Features::isCategorical($name) => self::str($record[$name]),
                default => self::num($record[$name]),
            };
        }
        return $row;
    }

    /**
     * @param list<array<string, mixed>> $records
     * @return list<list<string|float>>
     */
    public function rows(array $records): array
    {
        return array_map(fn (array $r): array => $this->row($r), $records);
    }

    private static function str(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    private static function num(mixed $v): float
    {
        return is_numeric($v) ? (float) $v : 0.0;
    }
}
