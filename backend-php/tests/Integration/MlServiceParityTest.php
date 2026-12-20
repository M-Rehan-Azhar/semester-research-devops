<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Kernel;
use App\Model\MlServiceClient;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * PHP backend + the real ml-service must reproduce the original Python
 * service's responses (research/pipeline/reference_service.py) exactly.
 * Skipped when ml-service is not running (set ML_SERVICE_URL).
 */
#[Group('integration')]
final class MlServiceParityTest extends TestCase
{
    private static ?Kernel $k = null;

    public static function setUpBeforeClass(): void
    {
        $config = TestApp::config();
        $client = new MlServiceClient($config->get('ML_SERVICE_URL'), $config->get('ML_SERVICE_TOKEN'), 60.0);
        try {
            $client->health();
            self::$k = TestApp::kernel($client);
        } catch (Throwable) {
            self::$k = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$k === null) {
            self::markTestSkipped('ml-service is not reachable at ML_SERVICE_URL');
        }
    }

    /** @return list<array{input: array<string, mixed>, predict: array<string, mixed>, plan: array<string, mixed>}> */
    private static function refs(): array
    {
        /** @var list<array{input: array<string, mixed>, predict: array<string, mixed>, plan: array<string, mixed>}> */
        return TestApp::fixture('reference_responses.json');
    }

    public function testPredictMatchesPythonReference(): void
    {
        self::assertNotNull(self::$k);
        foreach (self::refs() as $ref) {
            $r = TestApp::call(self::$k, 'POST', '/api/predict', $ref['input']);
            self::assertSame(200, $r->status, $r->body());
            $got = $r->decoded();
            foreach (['reach', 'rav'] as $head) {
                foreach (['probability', 'raw_score', 'threshold', 'base_rate', 'lift'] as $key) {
                    self::assertEqualsWithDelta($ref['predict'][$head][$key], $got[$head][$key], 1e-9, "$head.$key");
                }
                self::assertSame($ref['predict'][$head]['prediction'], $got[$head]['prediction']);
                self::assertSame($ref['predict'][$head]['label'], $got[$head]['label']);
                $exp = $ref['predict']['explanation'][$head];
                self::assertSame(array_column($exp, 'feature'), array_column($got['explanation'][$head], 'feature'));
                foreach ($exp as $i => $item) {
                    self::assertEqualsWithDelta($item['contribution'], $got['explanation'][$head][$i]['contribution'], 1e-9);
                    if (is_string($item['value'])) {
                        self::assertSame($item['value'], $got['explanation'][$head][$i]['value']);
                    } else {
                        self::assertEqualsWithDelta($item['value'], $got['explanation'][$head][$i]['value'], 1e-9);
                    }
                }
            }
            self::assertEqualsWithDelta($ref['predict']['audience_percentile'], $got['audience_percentile'], 1e-9);
        }
    }

    public function testPlannerMatchesPythonReference(): void
    {
        self::assertNotNull(self::$k);
        foreach (self::refs() as $ref) {
            $got = TestApp::call(self::$k, 'POST', '/api/plan', $ref['input'])->decoded();
            $exp = $ref['plan'];
            self::assertSame($exp['verdict'], $got['verdict']);
            self::assertSame($exp['supported_levers'], $got['supported_levers']);
            self::assertSame($exp['plans'], $got['plans']);
            self::assertEqualsWithDelta($exp['current'], $got['current'], 1e-9);
            self::assertEquals($exp['ungated_optimum']['settings'], $got['ungated_optimum']['settings']);
            self::assertEqualsWithDelta($exp['ungated_optimum']['probability'], $got['ungated_optimum']['probability'], 1e-9);
            foreach ($exp['levers'] as $lever => $info) {
                self::assertSame($info['supported'], $got['levers'][$lever]['supported']);
                self::assertEquals(array_column($info['model'], 'option'), array_column($got['levers'][$lever]['model'], 'option'));
                foreach ($info['model'] as $i => $m) {
                    self::assertEqualsWithDelta($m['probability'], $got['levers'][$lever]['model'][$i]['probability'], 1e-9);
                }
            }
        }
    }
}
