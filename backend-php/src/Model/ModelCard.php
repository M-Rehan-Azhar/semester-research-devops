<?php

declare(strict_types=1);

namespace App\Model;

use RuntimeException;

/**
 * The trained model's JSON card: schema, isotonic calibration curves,
 * thresholds, labels, evaluation metrics and the planner's lever evidence.
 * It is plain data (no code), written by research/pipeline/train.py.
 */
final class ModelCard
{
    /** @param array<string, mixed> $data */
    private function __construct(public readonly array $data)
    {
    }

    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            throw new RuntimeException("Model card not found: $path");
        }
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !isset($data['heads'], $data['schema'], $data['follower_quantiles'])) {
            throw new RuntimeException("Invalid model card: $path");
        }
        /** @var array<string, mixed> $data */
        return new self($data);
    }

    public function version(): string
    {
        return (string) $this->data['model_version'];
    }

    /** @return array<string, array<string, mixed>> head name => head metadata, in card order */
    public function heads(): array
    {
        /** @var array<string, array<string, mixed>> */
        return $this->data['heads'];
    }

    /** @return array<string, mixed> */
    public function head(string $name): array
    {
        return $this->heads()[$name] ?? throw new RuntimeException("Unknown head $name");
    }

    /** @return list<string> */
    public function headNames(): array
    {
        return array_keys($this->heads());
    }

    /** @return array<string, array{kind: string, options?: list<string>, min?: float|int, max?: float|int}> */
    public function schema(): array
    {
        /** @var array<string, array{kind: string, options?: list<string>, min?: float|int, max?: float|int}> */
        return $this->data['schema'];
    }

    public function calibrator(string $head): IsotonicCalibrator
    {
        /** @var array{x: list<float|int>, y: list<float|int>} $cal */
        $cal = $this->head($head)['calibration'];
        return new IsotonicCalibrator($cal['x'], $cal['y']);
    }

    public function threshold(string $head): float
    {
        return (float) $this->head($head)['threshold'];
    }

    /** @return list<float> */
    public function followerQuantiles(): array
    {
        /** @var list<float|int> $q */
        $q = $this->data['follower_quantiles'];
        return array_map('floatval', $q);
    }

    /** @return array<string, array{p_value: float, supported: bool, options: list<array<string, mixed>>}> */
    public function leverEvidence(): array
    {
        /** @var array<string, array{p_value: float, supported: bool, options: list<array<string, mixed>>}> */
        return $this->data['lever_evidence'] ?? [];
    }

    /**
     * Card without the internal parts (schema, quantiles, calibration curves).
     *
     * @return array<string, mixed>
     */
    public function publicCard(): array
    {
        $card = $this->data;
        unset($card['schema'], $card['follower_quantiles']);
        $heads = [];
        foreach ($this->heads() as $name => $head) {
            unset($head['calibration']);
            $heads[$name] = $head;
        }
        $card['heads'] = $heads;
        return $card;
    }
}
