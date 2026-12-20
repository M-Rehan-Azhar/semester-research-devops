<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Model\Features;
use App\Model\ScoringClient;

/** Deterministic stand-in for ml-service so unit/feature tests need no Python. */
final class FakeScoringClient implements ScoringClient
{
    public int $calls = 0;
    public bool $healthy = true;

    public function score(array $heads, array $rows): array
    {
        $this->calls++;
        $idx = array_flip(Features::MODEL);
        $out = [];
        foreach ($heads as $head) {
            $offset = $head === 'reach' ? -3.0 : -1.2;
            $out[$head] = array_map(static function (array $r) use ($idx, $offset): float {
                $z = $offset + 0.35 * log1p((float) $r[$idx['followers']])
                    - 0.02 * abs((float) $r[$idx['hour_of_day']] - 14)
                    + ($r[$idx['media_type']] === 'Video' ? 0.15 : 0.0)
                    + 0.01 * (float) $r[$idx['num_hashtags']]
                    + ((int) $r[$idx['day_of_week']]) * 0.005;
                $z += $offset > -2 ? -0.25 * log1p((float) $r[$idx['followers']]) : 0.0;
                return 1 / (1 + exp(-$z));
            }, $rows);
        }
        return $out;
    }

    public function shap(array $heads, array $row): array
    {
        $out = [];
        foreach ($heads as $h) {
            $out[$h] = array_map(static fn (int $i): float => ($i % 2 === 0 ? 1 : -1) * (0.01 * ($i + 1)),
                array_keys(Features::MODEL));
        }
        return $out;
    }

    public function health(): array
    {
        if (!$this->healthy) {
            throw new \RuntimeException('down');
        }
        return ['status' => 'ok', 'model_version' => 'fake'];
    }
}
