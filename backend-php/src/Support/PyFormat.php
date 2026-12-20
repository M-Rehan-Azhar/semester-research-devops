<?php

declare(strict_types=1);

namespace App\Support;

/** Formats values the way Python's str() does, so API messages match the research code. */
final class PyFormat
{
    public static function value(mixed $v): string
    {
        return match (true) {
            is_string($v) => $v,
            is_bool($v) => $v ? 'True' : 'False',
            $v === null => 'None',
            is_int($v) => (string) $v,
            is_float($v) => self::float($v),
            default => '<' . get_debug_type($v) . '>',
        };
    }

    public static function float(float $f): string
    {
        if (is_finite($f) && floor($f) === $f && abs($f) < 1e16) {
            return sprintf('%.1f', $f);
        }
        $s = var_export($f, true);
        return str_contains($s, 'E') ? strtolower($s) : $s;
    }

    /** @param list<string> $items */
    public static function list(array $items): string
    {
        return '[' . implode(', ', array_map(static fn (string $s): string => "'" . $s . "'", $items)) . ']';
    }
}
