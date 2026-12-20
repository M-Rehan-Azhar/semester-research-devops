<?php

declare(strict_types=1);

namespace App\Http;

use stdClass;

final class Request
{
    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers lower-case header names
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $headers = [],
        public readonly string $body = '',
    ) {
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (is_string($value) && str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            }
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $key => $name) {
            if (isset($_SERVER[$key]) && is_string($_SERVER[$key])) {
                $headers[$name] = $_SERVER[$key];
            }
        }
        $uri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
        $query = [];
        foreach ($_GET as $k => $v) {
            if (is_string($v)) {
                $query[(string) $k] = $v;
            }
        }
        $method = is_string($_SERVER['REQUEST_METHOD'] ?? null) ? $_SERVER['REQUEST_METHOD'] : 'GET';

        return new self(strtoupper($method), (string) parse_url($uri, PHP_URL_PATH), $query, $headers,
            (string) file_get_contents('php://input'));
    }

    /**
     * @param array<string, mixed>|list<mixed>|null $json
     * @param array<string, string> $headers
     */
    public static function create(string $method, string $path, array|null $json = null, array $headers = []): self
    {
        $parts = parse_url($path);
        $query = [];
        parse_str($parts['query'] ?? '', $query);
        $lower = [];
        foreach ($headers as $k => $v) {
            $lower[strtolower((string) $k)] = (string) $v;
        }
        /** @var array<string, string> $query */
        return new self(strtoupper($method), $parts['path'] ?? '/', $query, $lower,
            $json === null ? '' : (string) json_encode($json));
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function bearerToken(): ?string
    {
        $auth = $this->header('authorization') ?? '';
        return preg_match('/^Bearer\s+([A-Za-z0-9]+)$/', trim($auth), $m) === 1 ? $m[1] : null;
    }

    /**
     * The body when it is a JSON object, as an associative array; null otherwise
     * (invalid JSON, a list, a scalar, or an empty body).
     *
     * @return array<string, mixed>|null
     */
    public function jsonObject(): ?array
    {
        $decoded = json_decode($this->body, false, 64);
        if (!$decoded instanceof stdClass) {
            return null;
        }
        $assoc = json_decode($this->body, true, 64);
        return is_array($assoc) ? $assoc : [];
    }

    public function queryInt(string $name, int $default, int $min, int $max): int
    {
        $raw = $this->query[$name] ?? null;
        if ($raw === null || $raw === '' || preg_match('/^\d+$/', $raw) !== 1) {
            return $default;
        }
        return max($min, min($max, (int) $raw));
    }
}
