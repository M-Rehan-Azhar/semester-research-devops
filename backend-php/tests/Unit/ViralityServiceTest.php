<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Model\Features;
use App\Model\InputValidator;
use App\Model\ModelCard;
use App\Model\ViralityService;
use App\Tests\Support\FakeScoringClient;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ViralityServiceTest extends TestCase
{
    /** @return array<string, mixed> */
    private function record(): array
    {
        return (new InputValidator(TestApp::card()))->validate(TestApp::payload());
    }

    public function testPredictShape(): void
    {
        $fake = new FakeScoringClient();
        $r = (new ViralityService(TestApp::card(), $fake))->predict($this->record());
        foreach (['reach', 'rav'] as $head) {
            self::assertGreaterThanOrEqual(0.0, $r[$head]['probability']);
            self::assertLessThanOrEqual(1.0, $r[$head]['probability']);
            self::assertSame((int) ($r[$head]['probability'] >= $r[$head]['threshold']), $r[$head]['prediction']);
            self::assertEqualsWithDelta($r[$head]['probability'] / $r[$head]['base_rate'], $r[$head]['lift'], 1e-12);
        }
        self::assertCount(6, $r['explanation']['rav']);
        self::assertSame('Follower growth rate', $r['explanation']['rav'][0]['label']);   // largest |contribution|
        self::assertGreaterThan(0, $r['audience_percentile']);
        self::assertSame(1, $fake->calls, 'both heads are scored in one call');
    }

    public function testAudiencePercentileUsesTrainingQuantiles(): void
    {
        $svc = new ViralityService(TestApp::card(), new FakeScoringClient());
        self::assertEqualsWithDelta(100 / 101, $svc->audiencePercentile(0), 1e-12);
        self::assertSame(100.0, $svc->audiencePercentile(1e12));
    }

    public function testPlannerRecommendsNothingWithoutEvidence(): void
    {
        $fake = new FakeScoringClient();
        $plan = (new ViralityService(TestApp::card(), $fake))->plan($this->record());
        self::assertSame('no_supported_lever', $plan['verdict']);
        self::assertSame([], $plan['plans']);
        self::assertSame([], $plan['supported_levers']);
        self::assertGreaterThanOrEqual($plan['current'], $plan['ungated_optimum']['probability']);
        self::assertSame(array_keys(Features::CONTROLLABLE), array_keys($plan['levers']));
        self::assertCount(23, $plan['levers']['hour_of_day']['model']);
        self::assertSame('Mon', $plan['levers']['day_of_week']['model'][0]['option']);
        self::assertSame(1, $fake->calls, 'the planner must score everything in one batch');
    }

    public function testPlannerOnlyChangesSupportedLevers(): void
    {
        $card = TestApp::card();
        $data = $card->data;
        $data['lever_evidence']['hour_of_day']['supported'] = true;   // pretend hour had evidence
        $gated = (new ReflectionClass(ModelCard::class))->newInstanceWithoutConstructor();
        (new ReflectionClass(ModelCard::class))->getProperty('data')->setValue($gated, $data);

        $record = $this->record();
        $plan = (new ViralityService($gated, new FakeScoringClient()))->plan($record);
        self::assertSame('supported', $plan['verdict']);
        self::assertSame(['hour_of_day'], $plan['supported_levers']);
        self::assertCount(3, $plan['plans']);
        foreach ($plan['plans'] as $p) {
            self::assertSame((string) $record['day_of_week'], $p['settings']['day_of_week']);
            self::assertSame($record['media_type'], $p['settings']['media_type']);
            self::assertSame($record['num_hashtags'], $p['settings']['num_hashtags']);
            self::assertEqualsWithDelta($p['probability'] - $plan['current'], $p['gain'], 1e-12);
        }
        self::assertGreaterThanOrEqual($plan['plans'][1]['probability'], $plan['plans'][0]['probability']);
    }
}
