<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Http\HttpException;
use App\Model\InputValidator;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

final class InputValidatorTest extends TestCase
{
    private InputValidator $v;

    protected function setUp(): void
    {
        $this->v = new InputValidator(TestApp::card());
    }

    /**
     * @param array<string, mixed>|null $data
     * @return array<string, mixed>
     */
    private function error(?array $data): array
    {
        try {
            $this->v->validate($data);
        } catch (HttpException $e) {
            self::assertSame(400, $e->status);
            return $e->body;
        }
        self::fail('expected a validation error');
    }

    public function testValidPayloadIsCleaned(): void
    {
        $clean = $this->v->validate(TestApp::payload());
        self::assertSame('6', $clean['day_of_week']);
        self::assertSame('Instagram', $clean['platform']);
        self::assertSame(11218, $clean['followers']);
    }

    public function testNonObjectAndSchemaMismatch(): void
    {
        self::assertSame('Expected a JSON object', $this->error(null)['error']);
        $p = TestApp::payload();
        unset($p['platform']);
        $body = $this->error($p + ['likes' => 10, 'is_viral' => 1]);
        self::assertSame('Input schema mismatch', $body['error']);
        self::assertSame(['platform'], $body['missing']);
        self::assertSame(['likes', 'is_viral'], $body['extra']);
    }

    public function testCategoriesAndRanges(): void
    {
        $body = $this->error(array_merge(TestApp::payload(), [
            'platform' => 'MySpace', 'toxicity_score' => 500, 'sentiment_negative' => -0.2,
            'followers' => '100', 'verified' => true, 'day_of_week' => 6.0,
        ]));
        $f = $body['fields'];
        self::assertStringStartsWith("must be one of ['Facebook', 'Instagram'", $f['platform']);
        self::assertSame('must be between 0.0 and 100.0', $f['toxicity_score']);
        self::assertSame('must be between 0.0 and 1.0', $f['sentiment_negative']);
        self::assertSame('must be a number', $f['followers']);
        self::assertSame('must be a number', $f['verified']);
        self::assertArrayHasKey('day_of_week', $f);   // 6.0 is not the category "6"
    }

    public function testIsWeekendIsOptionalButMustAgree(): void
    {
        $p = array_merge(TestApp::payload(), ['day_of_week' => 6]);
        self::assertArrayNotHasKey('is_weekend', $this->v->validate($p + ['is_weekend' => 1]));
        self::assertArrayHasKey('is_weekend', $this->error($p + ['is_weekend' => 0])['fields']);
        self::assertArrayHasKey('is_weekend', $this->error($p + ['is_weekend' => 'yes'])['fields']);
        $p['day_of_week'] = '2';
        $this->v->validate($p + ['is_weekend' => false]);
        $this->addToAssertionCount(1);
    }
}
