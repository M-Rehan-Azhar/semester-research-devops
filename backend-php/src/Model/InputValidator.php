<?php

declare(strict_types=1);

namespace App\Model;

use App\Http\HttpException;
use App\Support\PyFormat;

/**
 * Validates the 17 pre-publication inputs against the model card schema.
 *
 * Rejects missing/extra fields (including targets and engagement columns),
 * unknown categories, non-numeric or out-of-range numbers, and an optional
 * is_weekend that contradicts day_of_week.
 */
final class InputValidator
{
    public function __construct(private readonly ModelCard $card)
    {
    }

    /**
     * @param array<string, mixed>|null $data decoded JSON object (null = not an object)
     * @return array<string, string|int|float> clean record in input order
     * @throws HttpException 400 with the same error bodies as the research API
     */
    public function validate(?array $data): array
    {
        if ($data === null) {
            throw new HttpException(400, ['error' => 'Expected a JSON object']);
        }
        $weekend = $data['is_weekend'] ?? null;   // optional, derived server-side
        unset($data['is_weekend']);
        $missing = array_values(array_filter(Features::INPUT, static fn (string $f): bool => !array_key_exists($f, $data)));
        $extra = array_values(array_filter(array_map('strval', array_keys($data)),
            static fn (string $f): bool => !in_array($f, Features::INPUT, true)));
        if ($missing !== [] || $extra !== []) {
            throw new HttpException(400, ['error' => 'Input schema mismatch', 'missing' => $missing, 'extra' => $extra]);
        }

        $schema = $this->card->schema();
        $problems = [];
        $clean = [];
        foreach (Features::INPUT as $name) {
            $rule = $schema[$name];
            $value = $data[$name];
            if ($rule['kind'] === 'category') {
                $text = PyFormat::value($value);
                $options = $rule['options'] ?? [];
                if (!in_array($text, $options, true)) {
                    $problems[$name] = 'must be one of ' . PyFormat::list($options);
                }
                $clean[$name] = $text;
                continue;
            }
            $min = (float) ($rule['min'] ?? -INF);
            $max = (float) ($rule['max'] ?? INF);
            if (!is_int($value) && !is_float($value)) {
                $problems[$name] = 'must be a number';
                $clean[$name] = 0;
            } elseif (!is_finite((float) $value)) {
                $problems[$name] = 'must be a finite number';
                $clean[$name] = 0;
            } else {
                if ($value < $min || $value > $max) {
                    $problems[$name] = 'must be between ' . PyFormat::float($min) . ' and ' . PyFormat::float($max);
                }
                $clean[$name] = $value;
            }
        }
        if ($weekend !== null && !isset($problems['day_of_week'])) {
            $expected = in_array(PyFormat::value($data['day_of_week']), ['5', '6'], true) ? 1 : 0;
            $flag = match (true) {
                is_bool($weekend) => (int) $weekend,
                (is_int($weekend) || is_float($weekend)) && in_array((float) $weekend, [0.0, 1.0], true) => (int) $weekend,
                default => null,
            };
            if ($flag !== $expected) {
                $problems['is_weekend'] = 'is derived from day_of_week (5 = Sat, 6 = Sun)';
            }
        }
        if ($problems !== []) {
            throw new HttpException(400, ['error' => 'Invalid input values', 'fields' => $problems]);
        }
        return $clean;
    }
}
