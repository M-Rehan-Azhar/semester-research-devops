<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Http\Request;
use App\Kernel;
use App\Tests\Support\FakeScoringClient;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

final class ApiTest extends TestCase
{
    private Kernel $k;
    private FakeScoringClient $fake;

    protected function setUp(): void
    {
        $this->fake = new FakeScoringClient();
        $this->k = TestApp::kernel($this->fake);
    }

    public function testHealthReportsModelServiceState(): void
    {
        $r = TestApp::call($this->k, 'GET', '/api/health');
        self::assertSame(200, $r->status);
        $body = $r->decoded();
        self::assertSame('ok', $body['status']);
        self::assertSame(['reach', 'rav'], $body['heads']);
        self::assertSame(17, $body['features']);
        self::assertSame(200, TestApp::call($this->k, 'GET', '/health')->status);

        $this->fake->healthy = false;
        $body = TestApp::call($this->k, 'GET', '/api/health')->decoded();
        self::assertSame('degraded', $body['status']);
        self::assertSame('unreachable', $body['ml_service']['status']);
    }

    public function testSchemaAndModelCard(): void
    {
        $schema = TestApp::call($this->k, 'GET', '/api/schema')->decoded();
        self::assertCount(17, $schema['features']);
        self::assertArrayHasKey('rav', $schema['thresholds']);
        $card = TestApp::call($this->k, 'GET', '/api/model-card')->decoded();
        self::assertArrayNotHasKey('calibration', $card['heads']['rav']);
        self::assertArrayNotHasKey('schema', $card);
        self::assertArrayNotHasKey('follower_quantiles', $card);
        self::assertGreaterThan($card['heads']['rav']['followers_only_baseline']['roc_auc'],
            $card['heads']['rav']['test_metrics']['roc_auc']);
    }

    public function testPredictAndPlan(): void
    {
        $r = TestApp::call($this->k, 'POST', '/api/predict', TestApp::payload());
        self::assertSame(200, $r->status, $r->body());
        $body = $r->decoded();
        self::assertSame(['reach', 'rav', 'audience_percentile', 'explanation', 'disclaimer'], array_keys($body));
        self::assertStringContainsString('"probability":', $r->body());

        $plan = TestApp::call($this->k, 'POST', '/api/plan', TestApp::payload())->decoded();
        self::assertSame('no_supported_lever', $plan['verdict']);
    }

    public function testPredictRejectsBadInput(): void
    {
        $bad = new Request('POST', '/api/predict', [], ['content-type' => 'application/json'], 'not-json');
        self::assertSame(400, $this->k->handle($bad)->status);
        self::assertSame(400, TestApp::call($this->k, 'POST', '/api/predict', [1, 2, 3])->status);
        foreach (['is_viral', 'likes', 'viral_coefficient'] as $leak) {
            $r = TestApp::call($this->k, 'POST', '/api/predict', TestApp::payload() + [$leak => 1]);
            self::assertSame(400, $r->status);
            self::assertContains($leak, $r->decoded()['extra']);
        }
        self::assertSame(0, $this->fake->calls, 'invalid input never reaches the model');
    }

    public function testRoutingAndCors(): void
    {
        self::assertSame(404, TestApp::call($this->k, 'GET', '/api/nope')->status);
        self::assertSame(405, TestApp::call($this->k, 'GET', '/api/predict')->status);

        $pre = $this->k->handle(new Request('OPTIONS', '/api/predict', [], ['origin' => 'http://localhost:4200']));
        self::assertSame(204, $pre->status);
        self::assertSame('http://localhost:4200', $pre->headers['Access-Control-Allow-Origin']);
        self::assertStringContainsString('Authorization', $pre->headers['Access-Control-Allow-Headers']);

        $evil = $this->k->handle(new Request('GET', '/api/health', [], ['origin' => 'http://evil.example']));
        self::assertArrayNotHasKey('Access-Control-Allow-Origin', $evil->headers);
    }

    public function testCatalog(): void
    {
        $list = TestApp::call($this->k, 'GET', '/api/catalog?platform=TikTok&per_page=5')->decoded();
        self::assertSame(5, count($list['items']));
        self::assertSame('TikTok', $list['items'][0]['platform']);
        $id = $list['items'][0]['post_id'];
        $post = TestApp::call($this->k, 'GET', "/api/catalog/$id")->decoded();
        self::assertSame('TikTok', $post['input']['platform']);
        self::assertArrayHasKey('rav', $post['outcome']);
        self::assertSame(404, TestApp::call($this->k, 'GET', '/api/catalog/99999')->status);
    }
}
