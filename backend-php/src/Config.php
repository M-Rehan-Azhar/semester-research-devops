<?php

declare(strict_types=1);

namespace App;

use App\Support\Env;

/** Runtime configuration from environment variables, with backend-php/.env as a fallback. */
final class Config
{
    /** @param array<string, string> $values */
    private function __construct(private readonly array $values, public readonly string $root)
    {
    }

    /** @param array<string, string> $overrides */
    public static function load(?string $root = null, array $overrides = []): self
    {
        $root ??= dirname(__DIR__);
        $values = Env::parse($root . '/.env');
        foreach (self::DEFAULTS as $key => $_) {
            $env = getenv($key);
            if ($env !== false && $env !== '') {
                $values[$key] = $env;
            }
        }
        return new self(array_merge(self::DEFAULTS, $values, $overrides), $root);
    }

    private const DEFAULTS = [
        'APP_ENV' => 'local',
        'ML_SERVICE_URL' => 'http://127.0.0.1:5001',
        'ML_SERVICE_TOKEN' => '',
        'ML_SERVICE_TIMEOUT' => '30',
        'MODEL_CARD_PATH' => '../ml-service/models/model_card.json',
        'CATALOG_PATH' => '../dataset/catalog_posts.csv',
        'DB_PATH' => 'var/app.sqlite',
        'CORS_ORIGINS' => 'http://localhost:4200,http://127.0.0.1:4200',
        'TOKEN_TTL_HOURS' => '24',
    ];

    public function get(string $key): string
    {
        return $this->values[$key] ?? '';
    }

    public function int(string $key): int
    {
        return (int) $this->get($key);
    }

    /** Resolve a configured path relative to backend-php/ (absolute paths and :memory: pass through). */
    public function path(string $key): string
    {
        $p = $this->get($key);
        if ($p === ':memory:' || str_starts_with($p, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $p) === 1) {
            return $p;
        }
        return $this->root . '/' . $p;
    }

    /** @return list<string> */
    public function list(string $key): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $this->get($key)))));
    }
}
