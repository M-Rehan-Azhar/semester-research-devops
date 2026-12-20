<?php

declare(strict_types=1);

namespace App\Support;

/** Tiny .env reader: KEY=value lines, # comments, optional quotes. Real env vars win. */
final class Env
{
    /** @return array<string, string> */
    public static function parse(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $values = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode('=', $line, 2));
            if (preg_match('/^(["\'])(.*)\1$/', $value, $m) === 1) {
                $value = $m[2];
            }
            $values[$key] = $value;
        }
        return $values;
    }
}
