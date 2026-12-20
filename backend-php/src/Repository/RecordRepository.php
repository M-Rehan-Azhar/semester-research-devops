<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use PDO;

/** Saved prediction records ("result submissions"), always scoped to their owner. */
final class RecordRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    public function create(int $userId, string $title, ?int $catalogPostId, array $input, array $result, string $modelVersion): array
    {
        /** @var array{probability: float, prediction: int} $rav */
        $rav = $result['rav'];
        /** @var array{probability: float} $reach */
        $reach = $result['reach'];
        $this->db->pdo->prepare(
            'INSERT INTO prediction_records (user_id, title, catalog_post_id, input_json, result_json,
             reach_probability, rav_probability, rav_prediction, model_version, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$userId, $title, $catalogPostId,
                json_encode($input, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
                json_encode($result, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
                self::exact($reach['probability']), self::exact($rav['probability']), $rav['prediction'],
                $modelVersion, Database::now()]);
        return (array) $this->find($userId, (int) $this->db->pdo->lastInsertId());
    }

    /** @return list<array<string, mixed>> newest first, without the large JSON blobs */
    public function listFor(int $userId, int $limit = 100): array
    {
        $stmt = $this->db->pdo->prepare(
            'SELECT id, title, catalog_post_id, reach_probability, rav_probability, rav_prediction, model_version, created_at
             FROM prediction_records WHERE user_id = ? ORDER BY id DESC LIMIT ?');
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = self::summary($row);
        }
        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function find(int $userId, int $id): ?array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM prediction_records WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $out = self::summary($row);
        $out['input'] = json_decode((string) $row['input_json'], true);
        $out['result'] = json_decode((string) $row['result_json'], true);
        return $out;
    }

    public function delete(int $userId, int $id): bool
    {
        $stmt = $this->db->pdo->prepare('DELETE FROM prediction_records WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);
        return $stmt->rowCount() > 0;
    }

    /** PDO casts floats with `precision` (14 digits); bind a round-trip-exact string instead. */
    private static function exact(float $f): string
    {
        return (string) json_encode($f, JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param array<mixed> $row
     * @return array<string, mixed>
     */
    private static function summary(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'catalog_post_id' => $row['catalog_post_id'] === null ? null : (int) $row['catalog_post_id'],
            'reach_probability' => (float) $row['reach_probability'],
            'rav_probability' => (float) $row['rav_probability'],
            'rav_prediction' => (int) $row['rav_prediction'],
            'model_version' => (string) $row['model_version'],
            'created_at' => (string) $row['created_at'],
        ];
    }
}
