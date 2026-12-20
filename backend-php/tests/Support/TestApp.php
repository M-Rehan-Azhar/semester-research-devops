<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Bootstrap;
use App\Config;
use App\Http\Request;
use App\Http\Response;
use App\Kernel;
use App\Model\ModelCard;
use App\Model\ScoringClient;

/** Builds an in-process API (in-memory SQLite, repository model card + catalog). */
final class TestApp
{
    public static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @param array<string, string> $overrides */
    public static function config(array $overrides = []): Config
    {
        return Config::load(dirname(__DIR__, 2), array_merge([
            'DB_PATH' => ':memory:',
            'MODEL_CARD_PATH' => self::root() . '/ml-service/models/model_card.json',
            'CATALOG_PATH' => self::root() . '/dataset/catalog_posts.csv',
            'CORS_ORIGINS' => 'http://localhost:4200',
        ], $overrides));
    }

    public static function kernel(?ScoringClient $models = null): Kernel
    {
        return Bootstrap::kernel(self::config(), $models ?? new FakeScoringClient());
    }

    public static function card(): ModelCard
    {
        return ModelCard::fromFile(self::root() . '/ml-service/models/model_card.json');
    }

    /** @return array<string, mixed> */
    public static function payload(): array
    {
        /** @var array<string, mixed> */
        return self::fixture('sample_payload.json');
    }

    public static function fixture(string $name): mixed
    {
        return json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/' . $name), true);
    }

    /**
     * @param array<string, mixed>|list<mixed>|null $json
     * @param array<string, string> $headers
     */
    public static function call(Kernel $k, string $method, string $path, array|null $json = null, array $headers = []): Response
    {
        return $k->handle(Request::create($method, $path, $json, $headers));
    }
}
