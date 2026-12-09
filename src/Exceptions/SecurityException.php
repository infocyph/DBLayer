<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Exceptions;

/**
 * Errors related to security policies (SQL injection, rate limiting, etc.).
 */
final class SecurityException extends DBException
{
    #[\Override]
    public static function invalidConfiguration(string $message): static
    {
        return new static('Invalid security configuration: ' . $message);
    }

    public static function rateLimitExceeded(
        #[\SensitiveParameter]
        string $key,
        int $maxAttempts,
        int $ttlSeconds,
    ): self {
        return new self(
            sprintf('Rate limit exceeded for redacted key (%d bytes): max %d attempts within %d seconds.', strlen($key), $maxAttempts, $ttlSeconds),
        );
    }

    public static function rateLimitStorageExhausted(int $maxEntries): self
    {
        return new self(
            "Rate limiter storage capacity of {$maxEntries} active buckets was exhausted.",
        );
    }

    public static function sqlInjectionDetected(string $pattern, string $fragment): self
    {
        return new self(
            'Potential SQL injection detected using pattern ['
            . $pattern
            . '] in redacted fragment ('
            . strlen($fragment)
            . ' bytes).',
        );
    }

    public static function unsafeOperation(string $message): self
    {
        return new self('Unsafe database operation: ' . $message);
    }

    public static function unsafeQuery(string $reason): self
    {
        return new self('Unsafe query detected: ' . $reason);
    }
}
