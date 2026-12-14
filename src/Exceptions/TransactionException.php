<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Exceptions;

use PDOException;
use Throwable;

/**
 * Errors related to transactions and savepoints.
 */
final class TransactionException extends DBException
{
    public static function beginFailed(string $message): self
    {
        return new self('Failed to begin transaction: ' . $message);
    }

    /** @internal */
    public static function cacheInvalidationAlsoFailed(self $primary, Throwable $cleanup): self
    {
        return new self(
            $primary->getMessage() . ' Cache invalidation after the uncertain commit also failed: ' . $cleanup->getMessage(),
            previous: $primary,
        )->withNativeFailure($primary);
    }

    public static function commitFailed(string $message): self
    {
        return new self('Failed to commit transaction: ' . $message);
    }

    public static function deadlockDetected(string $message = ''): self
    {
        $base = 'Transaction deadlock detected';

        if ($message !== '') {
            $base .= ': ' . $message;
        }

        return new self($base);
    }

    public static function failed(Throwable $previous): self
    {
        return new self(
            'Transaction failed: ' . $previous->getMessage(),
            previous: $previous,
        )->withNativeFailure($previous instanceof PDOException || $previous instanceof DBException ? $previous : null);
    }

    public static function isolationLevelError(string $level, string $reason): self
    {
        return new self("Invalid isolation level [{$level}]: {$reason}");
    }

    public static function lockWaitTimeout(string $resource): self
    {
        return new self(
            "Lock wait timeout exceeded while waiting for resource [{$resource}].",
        );
    }

    public static function maxNestingLevelExceeded(int $maxLevel): self
    {
        return new self("Maximum transaction nesting level [{$maxLevel}] exceeded.");
    }

    public static function nestedTransactionError(int $level, string $message): self
    {
        return new self("Nested transaction error at level {$level}: {$message}");
    }

    /**
     * No active transaction when commit/rollback/savepoint is attempted.
     */
    public static function notActive(): self
    {
        return new self('No active transaction is currently in progress.');
    }

    public static function ownershipLost(?Throwable $previous = null): self
    {
        return new self('Transaction lost its owned transaction boundary; no replacement frame was finalized.', previous: $previous);
    }

    public static function readOnlyViolation(): self
    {
        return new self('Transaction attempted write in read-only mode.');
    }

    public static function rollbackAlsoFailed(\Throwable $primary, \Throwable $rollback): self
    {
        return new self(
            'Transaction failed and rollback also failed: primary=[' . $primary->getMessage()
            . '], rollback=[' . $rollback->getMessage() . '].',
            0,
            $primary,
        );
    }

    public static function rollBackFailed(string $message): self
    {
        return new self('Failed to roll back transaction: ' . $message);
    }

    public static function savepointError(string $savepoint, string $operation): self
    {
        return new self(
            "Savepoint operation [{$operation}] failed for savepoint [{$savepoint}].",
        );
    }

    public static function savepointNotFound(string $savepoint): self
    {
        return new self("Savepoint [{$savepoint}] does not exist.");
    }

    /**
     * Transaction exceeded configured time limit.
     */
    public static function timeout(float $elapsedSeconds, int $maxSeconds): self
    {
        $elapsed = sprintf('%.4f', $elapsedSeconds);

        return new self(
            "Transaction timeout after {$elapsed} seconds (max allowed: {$maxSeconds} seconds).",
        );
    }
}
