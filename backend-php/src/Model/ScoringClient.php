<?php

declare(strict_types=1);

namespace App\Model;

/** Access to the trained models (implemented by the internal Python ml-service). */
interface ScoringClient
{
    /**
     * Raw (uncalibrated) probabilities per head for model-matrix rows.
     *
     * @param list<string> $heads
     * @param list<list<string|float>> $rows
     * @return array<string, list<float>>
     */
    public function score(array $heads, array $rows): array;

    /**
     * SHAP contributions (log-odds, one per model feature) for a single row.
     *
     * @param list<string> $heads
     * @param list<string|float> $row
     * @return array<string, list<float>>
     */
    public function shap(array $heads, array $row): array;

    /** @return array<string, mixed> the service's /health body */
    public function health(): array;
}
