<?php

namespace App\Domain\Messaging\Contracts;

use RuntimeException;

/**
 * Thrown when a platform API call fails (spec: messaging-platforms "Friendly
 * error responses"). Callers catch this, log with context, and surface a
 * friendly Persian message — never internal details.
 */
class PlatformException extends RuntimeException
{
    public static function requestFailed(string $platform, string $method, string $detail): self
    {
        return new self("[{$platform}] {$method} failed: {$detail}");
    }

    public static function notOk(string $platform, string $method, string $description): self
    {
        return new self("[{$platform}] {$method} returned an error: {$description}");
    }
}
