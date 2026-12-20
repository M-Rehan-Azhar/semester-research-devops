<?php

declare(strict_types=1);

namespace App\Repository;

use App\Model\Features;
use RuntimeException;

/**
 * Read-only catalog of real held-out posts (user-disjoint test split) with
 * their true outcomes, so users can load a real post and compare the model's
 * prediction with what actually happened. Source: dataset/catalog_posts.csv.
 */
final class CatalogRepository
{
    /** @var array<int, array{post_id: int, input: array<string, string|int|float>, outcome: array{reach: int, rav: int}}>|null */
    private ?array $posts = null;

    public function __construct(private readonly string $path)
    {
    }

    /**
     * @param array<string, string> $filters platform/topic/media_type
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int, facets: array<string, list<string>>}
     */
    public function search(array $filters, int $page, int $perPage): array
    {
        $posts = $this->all();
        $matches = array_values(array_filter($posts, static function (array $p) use ($filters): bool {
            foreach (['platform', 'topic', 'media_type'] as $key) {
                if (($filters[$key] ?? '') !== '' && $p['input'][$key] !== $filters[$key]) {
                    return false;
                }
            }
            return true;
        }));
        $facets = [];
        foreach (['platform', 'topic', 'media_type'] as $key) {
            $values = array_unique(array_map(static fn (array $p): string => (string) $p['input'][$key], $posts));
            sort($values);
            $facets[$key] = $values;
        }
        $items = array_map(static fn (array $p): array => [
            'post_id' => $p['post_id'],
            'platform' => $p['input']['platform'],
            'topic' => $p['input']['topic'],
            'media_type' => $p['input']['media_type'],
            'language' => $p['input']['language'],
            'followers' => $p['input']['followers'],
            'hour_of_day' => $p['input']['hour_of_day'],
            'day_of_week' => $p['input']['day_of_week'],
            'day_name' => Features::dayName($p['input']['day_of_week']),
        ], array_slice($matches, ($page - 1) * $perPage, $perPage));
        return ['items' => $items, 'total' => count($matches), 'page' => $page, 'per_page' => $perPage, 'facets' => $facets];
    }

    /** @return array{post_id: int, input: array<string, string|int|float>, outcome: array{reach: int, rav: int}}|null */
    public function find(int $id): ?array
    {
        return $this->all()[$id] ?? null;
    }

    public function count(): int
    {
        return count($this->all());
    }

    /** @return array<int, array{post_id: int, input: array<string, string|int|float>, outcome: array{reach: int, rav: int}}> */
    private function all(): array
    {
        if ($this->posts !== null) {
            return $this->posts;
        }
        $fh = @fopen($this->path, 'r');
        if ($fh === false) {
            throw new RuntimeException("Catalog not found: {$this->path}");
        }
        $header = fgetcsv($fh, escape: '');
        if ($header === false || in_array(null, $header, true)) {
            throw new RuntimeException('Catalog has no valid header row');
        }
        $header = array_map(static fn (?string $h): string => (string) $h, $header);
        $posts = [];
        while (($line = fgetcsv($fh, escape: '')) !== false) {
            if ($line === [null]) {
                continue;
            }
            $row = array_combine($header, $line);
            $input = [];
            foreach (Features::INPUT as $f) {
                $v = (string) $row[$f];
                $input[$f] = Features::isCategorical($f) ? $v : (preg_match('/^-?\d+$/', $v) === 1 ? (int) $v : (float) $v);
            }
            $id = (int) $row['post_id'];
            $posts[$id] = ['post_id' => $id, 'input' => $input,
                'outcome' => ['reach' => (int) $row['y_reach'], 'rav' => (int) $row['y_rav']]];
        }
        fclose($fh);
        return $this->posts = $posts;
    }
}
