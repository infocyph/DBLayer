<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Exceptions;

use Infocyph\DBLayer\Driver\Support\DriverProfile;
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
    private ?bool $atomicClaimInserted = null;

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

        return new static($message, (int) $throwable->getCode(), $throwable)
            ->withNativeFailure($throwable instanceof PDOException || $throwable instanceof self ? $throwable : null);
    }

    /**
     * Generic invalid configuration error.
     */
    public static function invalidConfiguration(string $message): static
    {
        return new static('Invalid configuration: ' . $message);
    }

    /**
     * Known native claim outcome if immediate post-execution work failed.
     * Null means no proven outcome; true does not guarantee outer commit.
     */
    public function atomicClaimInserted(): ?bool
    {
        return $this->atomicClaimInserted;
    }

    /**
     * Whether the native error proves a uniqueness violation for this driver.
     * It does not identify which constraint was violated.
     */
    public function isNativeUniqueViolation(string $driver): bool
    {
        return $this->nativeConstraintKind($driver) === 'unique';
    }

    /**
     * Classify the native constraint failure from structured metadata for the given driver.
     * SQL Server uses the same native code for foreign-key and CHECK violations.
     * @phpstan-return 'unique'|'foreign_key'|'check'|'not_null'|'foreign_key_or_check'|null
     * @psalm-return 'unique'|'foreign_key'|'check'|'not_null'|'foreign_key_or_check'|null
     */
    public function nativeConstraintKind(string $driver): ?string
    {
        return DriverProfile::nativeConstraintKind($driver, $this->nativeSqlState, $this->nativeDriverCode);
    }

    /** Native vendor error code, if available. */
    public function nativeDriverCode(): ?int
    {
        return $this->nativeDriverCode;
    }

    /**
     * Classify a native operational failure for the given canonical driver.
     * A connection failure may leave an in-flight statement's outcome unknown.
     */
    public function nativeFailureKind(string $driver): ?string
    {
        return DriverProfile::nativeFailureKind($driver, $this->nativeSqlState, $this->nativeDriverCode);
    }

    /** Native SQLSTATE, if available; never inferred from an error message. */
    public function nativeSqlState(): ?string
    {
        return $this->nativeSqlState;
    }

    protected function withAtomicClaimOutcome(bool $inserted): static
    {
        $this->atomicClaimInserted = $inserted;

        return $this;
    }

    /**
     * Preserve only structured metadata, not raw driver diagnostics or bound values.
     */
    protected function withNativeFailure(PDOException|self|null $failure): static
    {
        if ($failure instanceof self) {
            $this->atomicClaimInserted = $failure->atomicClaimInserted;
            $this->nativeSqlState = $failure->nativeSqlState;
            $this->nativeDriverCode = $failure->nativeDriverCode;

            return $this;
        }

        if ($failure instanceof PDOException) {
            $this->nativeSqlState = self::normalizeNativeState($failure->errorInfo[0] ?? $failure->getCode());
            $this->nativeDriverCode = self::normalizeNativeCode($failure->errorInfo[1] ?? null);
        }

        return $this;
    }

    private static function normalizeNativeCode(mixed $code): ?int
    {
        if (is_int($code)) {
            return $code;
        }

        return is_string($code) && preg_match('/\\A[0-9]{1,9}\\z/', $code) === 1 ? (int) $code : null;
    }

    private static function normalizeNativeState(mixed $state): ?string
    {
        return is_string($state) && preg_match('/\\A[A-Z0-9]{5}\\z/', $state) === 1 ? $state : null;
    }
}
