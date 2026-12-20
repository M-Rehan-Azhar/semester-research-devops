<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/** register -> login -> browse catalog -> submit a prediction record -> list/show -> isolation -> delete -> logout */
final class UserJourneyTest extends TestCase
{
    public function testFullJourney(): void
    {
        $k = TestApp::kernel();
        $reg = TestApp::call($k, 'POST', '/api/auth/register',
            ['name' => 'Rehan Azhar', 'email' => 'rehan@example.com', 'password' => 'virality-232074']);
        self::assertSame(201, $reg->status, $reg->body());
        self::assertSame(409, TestApp::call($k, 'POST', '/api/auth/register',
            ['name' => 'Rehan Azhar', 'email' => 'rehan@example.com', 'password' => 'virality-232074'])->status);

        $login = TestApp::call($k, 'POST', '/api/auth/login', ['email' => 'rehan@example.com', 'password' => 'virality-232074']);
        self::assertSame(200, $login->status);
        $auth = ['Authorization' => 'Bearer ' . $login->decoded()['token']];
        self::assertSame('Rehan Azhar', TestApp::call($k, 'GET', '/api/auth/me', null, $auth)->decoded()['user']['name']);

        // records require a login
        self::assertSame(401, TestApp::call($k, 'GET', '/api/records')->status);

        // pick a real catalog post and submit it
        $post = TestApp::call($k, 'GET', '/api/catalog/7')->decoded();
        $created = TestApp::call($k, 'POST', '/api/records',
            ['title' => 'Catalog post #7', 'catalog_post_id' => 7, 'input' => $post['input']], $auth);
        self::assertSame(201, $created->status, $created->body());
        $rec = $created->decoded();
        self::assertSame('Catalog post #7', $rec['title']);
        self::assertSame($post['outcome'], $rec['result']['actual_outcome']);
        self::assertSame($rec['rav_probability'], $rec['result']['rav']['probability']);

        // a second record with a default title from the sample payload
        $second = TestApp::call($k, 'POST', '/api/records', ['input' => TestApp::payload()], $auth)->decoded();
        self::assertSame('Instagram Food post', $second['title']);

        // validation goes through the same rules as /api/predict
        $bad = TestApp::call($k, 'POST', '/api/records', ['input' => ['platform' => 'X']], $auth);
        self::assertSame(400, $bad->status);
        self::assertSame(422, TestApp::call($k, 'POST', '/api/records',
            ['input' => TestApp::payload(), 'catalog_post_id' => 99999], $auth)->status);

        $list = TestApp::call($k, 'GET', '/api/records', null, $auth)->decoded()['items'];
        self::assertSame([$second['id'], $rec['id']], array_column($list, 'id'));
        $shown = TestApp::call($k, 'GET', '/api/records/' . $rec['id'], null, $auth)->decoded();
        self::assertSame($post['input']['platform'], $shown['input']['platform']);

        // another user cannot see or delete it
        $other = TestApp::call($k, 'POST', '/api/auth/register',
            ['name' => 'Someone Else', 'email' => 'other@example.com', 'password' => 'another-pass'])->decoded();
        $otherAuth = ['Authorization' => 'Bearer ' . $other['token']];
        self::assertSame([], TestApp::call($k, 'GET', '/api/records', null, $otherAuth)->decoded()['items']);
        self::assertSame(404, TestApp::call($k, 'GET', '/api/records/' . $rec['id'], null, $otherAuth)->status);
        self::assertSame(404, TestApp::call($k, 'DELETE', '/api/records/' . $rec['id'], null, $otherAuth)->status);

        self::assertSame(204, TestApp::call($k, 'DELETE', '/api/records/' . $rec['id'], null, $auth)->status);
        self::assertSame(404, TestApp::call($k, 'GET', '/api/records/' . $rec['id'], null, $auth)->status);

        self::assertSame(204, TestApp::call($k, 'POST', '/api/auth/logout', null, $auth)->status);
        self::assertSame(401, TestApp::call($k, 'GET', '/api/auth/me', null, $auth)->status);
    }
}
