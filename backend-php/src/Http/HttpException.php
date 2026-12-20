<?php

declare(strict_types=1);

namespace App\Http;

use RuntimeException;

/** An error that maps directly to an HTTP status and JSON body. */
final class HttpException extends RuntimeException
{
    /** @param array<string, mixed> $body */
    public function __construct(public readonly int $status, public readonly array $body)
    {
        parent::__construct(is_string($body['error'] ?? null) ? $body['error'] : 'HTTP ' . $status, $status);
    }

    public static function make(int $status, string $error): self
    {
        return new self($status, ['error' => $error]);
    }
}
