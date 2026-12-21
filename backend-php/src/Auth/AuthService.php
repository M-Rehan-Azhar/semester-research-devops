<?php

declare(strict_types=1);

namespace App\Auth;

use App\Database\Database;
use App\Http\HttpException;
use App\Http\Request;
use PDO;

/** Registration, password login and opaque bearer tokens (only SHA-256 hashes are stored). */
final class AuthService
{
    private const DUMMY_HASH = '$2y$10$i8lfke.rZ1wi74W.wYkb8.Gh4yjR/CBxj/fCSsCSzExMfiVi/Xij2';

    public function __construct(private readonly Database $db, private readonly int $ttlHours = 24)
    {
    }

    /**
     * @param array<string, mixed>|null $data
     * @return array{token: string, token_type: string, expires_at: string, user: array<string, mixed>}
     */
    public function register(?array $data): array
    {
        $name = trim(is_string($data['name'] ?? null) ? $data['name'] : '');
        $email = strtolower(trim(is_string($data['email'] ?? null) ? $data['email'] : ''));
        $password = is_string($data['password'] ?? null) ? $data['password'] : '';
        $fields = [];
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            $fields['name'] = 'must be 2-80 characters';
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 190) {
            $fields['email'] = 'must be a valid email address';
        }
        if (strlen($password) < 8 || strlen($password) > 128) {
            $fields['password'] = 'must be 8-128 characters';
        }
        if ($fields !== []) {
            throw new HttpException(422, ['error' => 'Invalid registration details', 'fields' => $fields]);
        }
        if ($this->findByEmail($email) !== null) {
            throw new HttpException(409, ['error' => 'An account with this email already exists',
                'fields' => ['email' => 'is already registered']]);
        }
        $stmt = $this->db->pdo->prepare(
            'INSERT INTO users (name, email, password_hash, created_at) VALUES (?, ?, ?, ?)');
        $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), Database::now()]);
        return $this->issueToken((int) $this->db->pdo->lastInsertId());
    }

    /**
     * @param array<string, mixed>|null $data
     * @return array{token: string, token_type: string, expires_at: string, user: array<string, mixed>}
     */
    public function login(?array $data): array
    {
        $email = strtolower(trim(is_string($data['email'] ?? null) ? $data['email'] : ''));
        $password = is_string($data['password'] ?? null) ? $data['password'] : '';
        $user = $email === '' ? null : $this->findByEmail($email);
        // Always run a hash check so response time does not reveal whether the email exists.
        $hash = $user === null ? self::DUMMY_HASH : (string) $user['password_hash'];
        if (!password_verify($password, $hash) || $user === null) {
            throw HttpException::make(401, 'Invalid email or password');
        }
        return $this->issueToken((int) $user['id']);
    }

    /** @return array{id: int, name: string, email: string, created_at: string} */
    public function requireUser(Request $request): array
    {
        $token = $request->bearerToken();
        if ($token === null) {
            throw HttpException::make(401, 'Authentication required');
        }
        $stmt = $this->db->pdo->prepare(
            'SELECT u.id, u.name, u.email, u.created_at FROM api_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = ? AND t.expires_at > ?');
        $stmt->execute([hash('sha256', $token), Database::now()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw HttpException::make(401, 'Invalid or expired token');
        }
        return ['id' => (int) $row['id'], 'name' => (string) $row['name'],
            'email' => (string) $row['email'], 'created_at' => (string) $row['created_at']];
    }

    public function logout(Request $request): void
    {
        $token = $request->bearerToken();
        if ($token !== null) {
            $this->db->pdo->prepare('DELETE FROM api_tokens WHERE token_hash = ?')->execute([hash('sha256', $token)]);
        }
    }

    /** @return array{token: string, token_type: string, expires_at: string, user: array<string, mixed>} */
    private function issueToken(int $userId): array
    {
        $this->db->pdo->prepare('DELETE FROM api_tokens WHERE expires_at <= ?')->execute([Database::now()]);
        $token = bin2hex(random_bytes(32));
        $expires = gmdate('Y-m-d\TH:i:s\Z', time() + $this->ttlHours * 3600);
        $this->db->pdo->prepare('INSERT INTO api_tokens (user_id, token_hash, created_at, expires_at) VALUES (?, ?, ?, ?)')
            ->execute([$userId, hash('sha256', $token), Database::now(), $expires]);
        $stmt = $this->db->pdo->prepare('SELECT id, name, email, created_at FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        /** @var array<string, mixed> $user */
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        return ['token' => $token, 'token_type' => 'Bearer', 'expires_at' => $expires, 'user' => $user];
    }

    /** @return array<string, mixed>|null ***/
    private function findByEmail(string $email): ?array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        /** @var array<string, mixed>|null */
        return is_array($row) ? $row : null;
    }
}
