<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Exceptions;

use PDOException;
use RuntimeException;
use Throwable;

/**
 * Base exception for all DBLayer-related errors.
 *
 * All domain-specific exceptions MUST extend this class.
 *
 * @phpstan-consistent-constructor
 * @psalm-consistent-constructor
 */
class DBException extends RuntimeException
{
    private ?int $nativeDriverCode = null;

    private ?string $nativeSqlState = null;

    /**
     * Wrap a lower-level throwable into a DBLayer exception.
     *
     * @param Throwable $throwable The original error.
     * @param string|null $prefix Optional context prefix for the message.
     */
    public static function fromThrowable(
        Throwable $throwable,
        ?string $prefix = null,
    ): static {
        $message = $throwable->getMessage();

        if ($prefix !== null && $prefix !== '') {
            $message = $prefix . ': ' . $message;
        }

        return new static($message, (int) $throwable->getCode(), $throwable);
    }

    /**
     * Generic invalid configuration error.
     */
    public static function invalidConfiguration(string $message): static
    {
        return new static('Invalid configuration: ' . $message);
    }

    /**
     * Whether the native error proves a uniqueness violation for this driver.
     * It does not identify which constraint was violated.
     */
    public function isNativeUniqueViolation(string $driver): bool
    {
        return match ($driver) {
            'pgsql' => $this->nativeSqlState === '23505',
            'mysql', 'mariadb' => $this->nativeSqlState === '23000' && $this->nativeDriverCode === 1062,
            'sqlite' => $this->nativeSqlState === '23000' && in_array($this->nativeDriverCode, [1555, 2067], true),
            'mssql' => $this->nativeSqlState === '23000' && in_array($this->nativeDriverCode, [2601, 2627], true),
            default => false,
        };
    }

    /** Native vendor error code, if available. */
    public function nativeDriverCode(): ?int
    {
        return $this->nativeDriverCode;
    }

    /** Native SQLSTATE, if available; never inferred from an error message. */
    public function nativeSqlState(): ?string
    {
        return $this->nativeSqlState;
    }

    /**
     * Preserve only structured metadata, not raw driver diagnostics or bound values.
     */
    protected function withNativeFailure(PDOException|self|null $failure): static
    {
        if ($failure instanceof self) {
            $this->nativeSqlState = $failure->nativeSqlState;
            $this->nativeDriverCode = $failure->nativeDriverCode;

            return $this;
        }

        if ($failure instanceof PDOException) {
            /** @var mixed $state */
            $state = $failure->errorInfo[0] ?? $failure->getCode();
            if (is_string($state) && preg_match('/\A[A-Z0-9]{5}\z/', $state) === 1) {
                $this->nativeSqlState = $state;
            }

            /** @var mixed $code */
            $code = $failure->errorInfo[1] ?? null;
            if (is_int($code)) {
                $this->nativeDriverCode = $code;
            } elseif (is_string($code) && preg_match('/\A[0-9]{1,9}\z/', $code) === 1) {
                $this->nativeDriverCode = (int) $code;
            }
        }

        return $this;
    }
}
