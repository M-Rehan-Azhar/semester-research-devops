<?php

declare(strict_types=1);

namespace App\Model;

use InvalidArgumentException;

/**
 * Piecewise-linear isotonic calibration curve (stored in the model card).
 * Behaves exactly like numpy.interp(p, x, y): clamps outside [x0, xn].
 */
final class IsotonicCalibrator
{
    /** @var list<float> */
    private array $x;
    /** @var list<float> */
    private array $y;

    /**
     * @param list<float|int> $x ascending
     * @param list<float|int> $y
     */
    public function __construct(array $x, array $y)
    {
        if ($x === [] || count($x) !== count($y)) {
            throw new InvalidArgumentException('Calibration curve needs equal, non-empty x and y');
        }
        $this->x = array_map('floatval', $x);
        $this->y = array_map('floatval', $y);
    }

    public function __invoke(float $p): float
    {
        $x = $this->x;
        $y = $this->y;
        $n = count($x);
        if ($p <= $x[0]) {
            return $p < $x[0] ? $y[0] : $y[$this->lastIndexAtMost($p)];
        }
        if ($p >= $x[$n - 1]) {
            return $y[$n - 1];
        }
        $j = $this->lastIndexAtMost($p);
        if ($x[$j] == $p) {
            return $y[$j];
        }
        $slope = ($y[$j + 1] - $y[$j]) / ($x[$j + 1] - $x[$j]);
        return $slope * ($p - $x[$j]) + $y[$j];
    }

    /**
     * @param list<float> $scores
     * @return list<float>
     */
    public function many(array $scores): array
    {
        return array_map(fn (float $p): float => $this($p), $scores);
    }

    /** Largest j with x[j] <= p (x[0] <= p guaranteed by callers). */
    private function lastIndexAtMost(float $p): int
    {
        $lo = 0;
        $hi = count($this->x) - 1;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            if ($this->x[$mid] <= $p) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        return $lo;
    }
}
