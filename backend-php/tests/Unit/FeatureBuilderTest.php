<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Model\FeatureBuilder;
use App\Model\Features;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

final class FeatureBuilderTest extends TestCase
{
    public function testMatchesPythonPrepareFeatures(): void
    {
        /** @var array{records: list<array<string, mixed>>, expected: list<list<string|float>>} $fx */
        $fx = TestApp::fixture('feature_parity.json');
        $builder = new FeatureBuilder();
        foreach ($fx['records'] as $i => $record) {
            $row = $builder->row($record);
            self::assertCount(count(Features::MODEL), $row);
            foreach (Features::MODEL as $j => $feature) {
                $expected = $fx['expected'][$i][$j];
                if (Features::isCategorical($feature)) {
                    self::assertSame($expected, $row[$j], "row $i $feature");
                } else {
                    self::assertIsFloat($row[$j]);
                    self::assertEqualsWithDelta((float) $expected, $row[$j], 1e-12, "row $i $feature");
                }
            }
        }
    }

    public function testDerivedFeaturesAndSentimentCleaning(): void
    {
        $raw = array_merge(TestApp::payload(), ['sentiment_negative' => -0.1, 'sentiment_positive' => 0.6,
            'sentiment_neutral' => 0.5, 'day_of_week' => 6]);
        $row = array_combine(Features::MODEL, (new FeatureBuilder())->row($raw));
        self::assertSame(0.0, $row['sentiment_negative']);
        $sum = 0.0;
        foreach (Features::SENTIMENT as $f) {
            self::assertIsFloat($row[$f]);
            $sum += $row[$f];
        }
        self::assertEqualsWithDelta(1.0, $sum, 1e-12);
        self::assertSame(1.0, $row['is_weekend']);
        self::assertSame('6', $row['day_of_week']);
        self::assertSame(11218 / 1924, $row['follower_growth_rate']);
    }
}
