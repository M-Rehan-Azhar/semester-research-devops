<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Model\IsotonicCalibrator;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IsotonicCalibratorTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function heads(): iterable
    {
        yield 'reach' => ['reach'];
        yield 'rav' => ['rav'];
    }

    #[DataProvider('heads')]
    public function testMatchesNumpyInterpOnTheShippedCurves(string $head): void
    {
        /** @var array<string, array{raw: list<float>, calibrated: list<float>}> $fx */
        $fx = TestApp::fixture('calibration_parity.json');
        $cal = TestApp::card()->calibrator($head);
        self::assertGreaterThan(100, count($fx[$head]['raw']));
        foreach ($fx[$head]['raw'] as $i => $raw) {
            self::assertEqualsWithDelta($fx[$head]['calibrated'][$i], $cal($raw), 1e-12, "raw=$raw");
        }
    }

    public function testClampsAndInterpolates(): void
    {
        $cal = new IsotonicCalibrator([0.2, 0.4, 0.8], [0.1, 0.3, 0.3]);
        self::assertSame(0.1, $cal(0.0));
        self::assertSame(0.3, $cal(1.0));
        self::assertEqualsWithDelta(0.2, $cal(0.3), 1e-15);
        self::assertSame(0.3, $cal(0.4));
        self::assertSame([0.1, 0.3], $cal->many([0.1, 0.9]));
    }
}
