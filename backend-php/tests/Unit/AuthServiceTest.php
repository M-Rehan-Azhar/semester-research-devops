<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Auth\AuthService;
use App\Database\Database;
use App\Http\HttpException;
use App\Http\Request;
use PHPUnit\Framework\TestCase;

final class AuthServiceTest extends TestCase
{
    private Database $db;
    private AuthService $auth;

    protected function setUp(): void
    {
        $this->db = new Database(':memory:');
        $this->auth = new AuthService($this->db);
    }

    private function statusOf(callable $fn): int
    {
        try {
            $fn();
        } catch (HttpException $e) {
            return $e->status;
        }
        return 200;
    }

    public function testRegisterLoginAndTokens(): void
    {
        $reg = $this->auth->register(['name' => 'Rehan', 'email' => ' Rehan@Example.com ', 'password' => 'correct-horse']);
        self::assertSame('rehan@example.com', $reg['user']['email']);
        self::assertSame(64, strlen($reg['token']));

        $stmt = $this->db->pdo->query('SELECT token_hash, (SELECT password_hash FROM users) AS pw FROM api_tokens');
        self::assertNotFalse($stmt);
        $stored = $stmt->fetch();
        self::assertIsArray($stored);
        self::assertSame(hash('sha256', $reg['token']), $stored['token_hash']);   // only the hash is stored
        self::assertTrue(password_verify('correct-horse', $stored['pw']));

        $login = $this->auth->login(['email' => 'rehan@example.com', 'password' => 'correct-horse']);
        $req = new Request('GET', '/api/auth/me', [], ['authorization' => 'Bearer ' . $login['token']]);
        self::assertSame('Rehan', $this->auth->requireUser($req)['name']);

        $this->auth->logout($req);
        self::assertSame(401, $this->statusOf(fn () => $this->auth->requireUser($req)));
    }

    public function testRejectsBadInput(): void
    {
        $this->auth->register(['name' => 'A User', 'email' => 'a@b.co', 'password' => '12345678']);
        self::assertSame(409, $this->statusOf(fn () => $this->auth->register(['name' => 'X Y', 'email' => 'A@B.co', 'password' => '12345678'])));
        self::assertSame(422, $this->statusOf(fn () => $this->auth->register(['name' => 'X', 'email' => 'nope', 'password' => 'short'])));
        self::assertSame(422, $this->statusOf(fn () => $this->auth->register(null)));
        self::assertSame(401, $this->statusOf(fn () => $this->auth->login(['email' => 'a@b.co', 'password' => 'wrong-pass'])));
        self::assertSame(401, $this->statusOf(fn () => $this->auth->login(['email' => 'ghost@b.co', 'password' => '12345678'])));
        self::assertSame(401, $this->statusOf(fn () => $this->auth->requireUser(new Request('GET', '/', [], ['authorization' => 'Bearer abc']))));
        self::assertSame(401, $this->statusOf(fn () => $this->auth->requireUser(new Request('GET', '/'))));
    }
}
