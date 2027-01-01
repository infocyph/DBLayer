<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Transaction;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Driver\PostgreSQL\PostgreSQLDriver;
use Infocyph\DBLayer\Driver\Support\DriverProfile;
use Infocyph\DBLayer\Events\DatabaseEvents\TransactionBeginning;
use Infocyph\DBLayer\Events\DatabaseEvents\TransactionCommitted;
use Infocyph\DBLayer\Events\DatabaseEvents\TransactionRolledBack;
use Infocyph\DBLayer\Events\Events;
use Infocyph\DBLayer\Exceptions\TransactionException;
use PDO;
use PDOException;
use Throwable;

final class Transaction
{
    private const int BASE_BACKOFF_US = 100_000;

    private const int MAX_ATTEMPTS = 3;

    /** @var array<int,list<array{callback:callable():void,cacheInvalidation:bool}>> */
    private array $afterCommitCallbacks = [];

    private int $level = 0;

    /** @var array<int,string> */
    private array $savepoints = [];

    private int $savepointSequence = 0;

    private ?float $startedAt = null;

    /**
     * @var array{
     *     total:int,
     *     committed:int,
     *     rolled_back:int,
     *     deadlocks:int,
     *     in_transaction:bool,
     *     current_level:int,
     *     savepoints:int,
     *     elapsed_time:float
     * }
     */
    private array $stats = ['total' => 0, 'committed' => 0, 'rolled_back' => 0, 'deadlocks' => 0, 'in_transaction' => false, 'current_level' => 0, 'savepoints' => 0, 'elapsed_time' => 0.0];

    /** @var array<int,\stdClass> */
    private array $tokens = [];

    private ?PDO $writer = null;

    public function __construct(private readonly Connection $connection) {}

    public function afterCommit(callable $callback): void
    {
        $this->queueAfterCommit($callback, false);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function begin(): void
    {
        $this->beginFrame();
        $this->dispatchBeginning();
    }

    /**
     * Acquire a frame before dispatching observers and retain its identity.
     *
     * @internal
     * @throws Throwable
     */
    public function beginOwned(): \stdClass
    {
        $token = $this->beginFrame();

        try {
            $this->dispatchBeginning();
            $this->assertOwnedFrame($token);
        } catch (Throwable $primary) {
            $this->recoverFailedAttempt($token, false, $primary);

            throw $primary;
        }

        return $token;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Throwable
     */
    public function commit(): void
    {
        if ($this->level === 0) {
            return;
        }
        $this->assertWriter();
        if ($this->level > 1) {
            $completedLevel = $this->level;
            $targetLevel = $completedLevel - 1;
            $this->releaseSavepoint($targetLevel);
            unset($this->tokens[$completedLevel], $this->savepoints[$targetLevel]);
            $this->level = $targetLevel;
            $this->stats['current_level'] = $this->level;
            $this->promoteAfterCommitCallbacks($completedLevel, $targetLevel);

            return;
        }
        $this->commitTopLevel();
        $durationMs = $this->transactionDurationMs();
        $this->stats['committed']++;
        $this->level = 0;
        $this->stats['current_level'] = 0;
        $this->finishTopLevel();
        $callbacks = $this->drainAfterCommitCallbacks();

        try {
            $this->runAfterCommitCallbacks($callbacks);
        } finally {
            Events::dispatch('db.transaction.committed', [new TransactionCommitted($this->connection, $durationMs)]);
        }
    }

    /**
     * @throws \Throwable
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     */
    public function execute(callable $callback, int $attempts = 1, bool $readOnly = false): mixed
    {
        $readOnlyDriver = $readOnly ? $this->readOnlyDriver() : null;
        $attempts = max(1, min($attempts, self::MAX_ATTEMPTS));
        $attempt = 0;
        beginning:
        $attempt++;

        $token = null;
        $committing = false;

        try {
            $token = $this->beginFrame();
            $readOnlyDriver?->applyReadOnlyTransaction($this->assertWriter());
            $this->dispatchBeginning();
            $this->assertOwnedFrame($token);
            $result = $callback($this->connection);
            $this->assertOwnedFrame($token);
            $committing = true;
            $this->commit();

            return $result;
        } catch (Throwable $e) {
            $this->recoverFailedAttempt($token, $committing, $e);
            if (!$committing && $attempt < $attempts && $this->causedByRetryableTransactionError($e)) {
                $this->stats['deadlocks']++;
                $this->backoff($attempt);
                goto beginning;
            }

            throw TransactionException::failed($e);
        }
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }

    /**
     * @return array{
     *     total:int,
     *     committed:int,
     *     rolled_back:int,
     *     deadlocks:int,
     *     in_transaction:bool,
     *     current_level:int,
     *     savepoints:int,
     *     elapsed_time:float
     * }
     */
    public function getStats(): array
    {
        return $this->stats;
    }

    public function inTransaction(): bool
    {
        return $this->level > 0;
    }

    /**
     * @internal
     * @param callable():void $callback
     */
    public function invalidateCacheAfterCommit(callable $callback): void
    {
        $this->queueAfterCommit($callback, true);
    }

    public function level(): int
    {
        return $this->level;
    }

    public function resetStats(): void
    {
        $this->stats = ['total' => 0, 'committed' => 0, 'rolled_back' => 0, 'deadlocks' => 0, 'in_transaction' => $this->level > 0, 'current_level' => $this->level, 'savepoints' => 0, 'elapsed_time' => 0.0];
        $this->startedAt = $this->level > 0 ? microtime(true) : null;
        if ($this->level === 0) {
            $this->afterCommitCallbacks = [];
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     * @throws \InvalidArgumentException
     */
    public function rollBack(): void
    {
        if ($this->level === 0) {
            return;
        }
        $this->assertWriter();
        if ($this->level > 1) {
            $completedLevel = $this->level;
            $targetLevel = $completedLevel - 1;
            $this->rollbackToSavepoint($targetLevel);
            $this->discardAfterCommitCallbacks($completedLevel);
            unset($this->tokens[$completedLevel], $this->savepoints[$targetLevel]);
            $this->level = $targetLevel;
            $this->stats['current_level'] = $this->level;

            return;
        }
        if (!$this->connection->rollBackNativeTransaction()) {
            throw TransactionException::rollBackFailed($this->nativeErrorMessage($this->connection->getPdo(), 'The PDO driver returned false.'));
        }
        $durationMs = $this->transactionDurationMs();
        $this->discardAfterCommitCallbacks(1);
        $this->stats['rolled_back']++;
        $this->level = 0;
        $this->stats['current_level'] = 0;
        $this->finishTopLevel();
        Events::dispatch('db.transaction.rolled_back', [new TransactionRolledBack($this->connection, $durationMs)]);
    }

    /**
     * Identity of the currently active managed transaction frame.
     *
     * @internal
     */
    public function token(): ?\stdClass
    {
        return $this->tokens[$this->level] ?? null;
    }

    /** @throws Throwable */
    private function assertOwnedFrame(\stdClass $token): void
    {
        if (!$this->ownsFrame($token)) {
            throw TransactionException::ownershipLost();
        }
    }

    /** @throws Throwable */
    private function assertWriter(): PDO
    {
        $writer = $this->writer;
        if ($writer === null || !$this->connection->isConnected() || $this->connection->getPdo() !== $writer) {
            throw TransactionException::ownershipLost();
        }

        return $writer;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function backoff(int $attempt): void
    {
        $this->connection->cooperativeSleep(
            (self::BASE_BACKOFF_US * max(1, $attempt)) / 1_000_000,
        );
    }

    /** @throws Throwable */
    private function beginFrame(): \stdClass
    {
        if ($this->level === 0) {
            $writer = $this->connection->getPdo();
            $this->beginTopLevel();
            $this->writer = $writer;
            $this->stats['total']++;
            $this->stats['in_transaction'] = true;
            $this->startedAt = microtime(true);
        } else {
            $this->assertWriter();
            $this->createSavepoint($this->level);
            $this->stats['savepoints']++;
        }
        $this->level++;
        $token = new \stdClass();
        $this->tokens[$this->level] = $token;
        $this->stats['current_level'] = $this->level;

        return $token;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    private function beginTopLevel(): void
    {
        if (!$this->connection->beginNativeTransaction()) {
            throw TransactionException::beginFailed($this->nativeErrorMessage($this->connection->getPdo(), 'The PDO driver returned false.'));
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    private function causedByRetryableTransactionError(Throwable $e): bool
    {
        return DriverProfile::causedByRetryableTransactionError($this->connection->getDriverName(), $e);
    }

    /**
     * Preserve deterministic native failures but discard an explicitly ambiguous
     * top-level COMMIT for both manual and callback transaction owners.
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     * @throws PDOException
     */
    private function commitTopLevel(): void
    {
        try {
            if ($this->connection->commitNativeTransaction()) {
                return;
            }
            $info = $this->connection->getPdo()->errorInfo();
        } catch (PDOException $failure) {
            if ($this->isAmbiguousCommitState($failure->errorInfo ?? [], (string) $failure->getCode())) {
                $this->discardAmbiguousCommit(TransactionException::failed($failure));
            }

            throw $failure;
        }

        $message = $info[2] ?? null;
        $failure = TransactionException::commitFailed(is_string($message) && $message !== '' ? $message : 'The PDO driver returned false.');
        if ($this->isAmbiguousCommitState($info, '')) {
            $this->discardAmbiguousCommit($failure);
        }

        throw $failure;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function createSavepoint(int $level): void
    {
        if (!$this->connection->getCapabilities()->supportsSavepoints) {
            throw TransactionException::failed(new \LogicException('Nested transactions require driver savepoint support.'));
        }
        $savepoint = 'trans_' . ++$this->savepointSequence;
        $this->executeSavepoint(DriverProfile::createSavepointSql($this->connection->getDriverName(), $savepoint));
        $this->savepoints[$level] = $savepoint;
    }

    private function discardAfterCommitCallbacks(int $fromLevel): void
    {
        foreach (array_keys($this->afterCommitCallbacks) as $level) {
            if ($level >= $fromLevel) {
                unset($this->afterCommitCallbacks[$level]);
            }
        }
    }

    /**
     * @param list<array{callback:callable():void,cacheInvalidation:bool}>|null $callbacks
     * @throws TransactionException
     */
    private function discardAmbiguousCommit(TransactionException $primary, ?array $callbacks = null): never
    {
        $callbacks ??= $this->drainAfterCommitCallbacks();
        $this->level = 0;
        $this->stats['current_level'] = 0;
        $this->finishTopLevel();
        $this->connection->disconnect();

        try {
            $this->runAfterCommitCallbacks($callbacks, ambiguous: true);
        } catch (Throwable $cleanup) {
            throw TransactionException::cacheInvalidationAlsoFailed($primary, $cleanup);
        }

        throw $primary;
    }

    private function dispatchBeginning(): void
    {
        if ($this->level === 1) {
            Events::dispatch('db.transaction.beginning', [new TransactionBeginning($this->connection)]);
        }
    }

    /** @return list<array{callback:callable():void,cacheInvalidation:bool}> */
    private function drainAfterCommitCallbacks(): array
    {
        if ($this->afterCommitCallbacks === []) {
            return [];
        }
        ksort($this->afterCommitCallbacks);
        $callbacks = array_merge(...array_values($this->afterCommitCallbacks));
        $this->afterCommitCallbacks = [];

        return $callbacks;
    }

    /** @throws Throwable */
    private function executeSavepoint(string $sql): void
    {
        $token = $this->token() ?? throw TransactionException::ownershipLost();
        $writer = $this->assertWriter();
        $this->connection->executePinnedSchemaStatement($sql, $writer);
        $this->assertOwnedFrame($token);
    }

    private function finishTopLevel(): void
    {
        $this->tokens = [];
        $this->savepoints = [];
        $this->writer = null;
        if ($this->startedAt !== null) {
            $this->stats['elapsed_time'] += microtime(true) - $this->startedAt;
        }
        $this->startedAt = null;
        $this->stats['in_transaction'] = false;
    }

    /**
     * SQLSTATE connection exceptions and unknown completion, plus native
     * connection-loss codes already recognized by the library.
     *
     * @param array<array-key,mixed> $info
     */
    private function isAmbiguousCommitState(array $info, string $code): bool
    {
        $state = $info[0] ?? null;
        if (!is_string($state)) {
            $state = $code;
        }
        if (str_starts_with($state, '08') || in_array($state, ['40003', '57P01', '57P02', '57P03'], true)) {
            return true;
        }

        return in_array($code, ['2006', '2013'], true) || in_array($info[1] ?? null, [2006, 2013, '2006', '2013'], true);
    }

    private function nativeErrorMessage(PDO $pdo, string $fallback): string
    {
        $message = $pdo->errorInfo()[2] ?? null;

        return is_string($message) && $message !== '' ? $message : $fallback;
    }

    /** @throws Throwable */
    private function ownsFrame(\stdClass $token): bool
    {
        return $this->token() === $token
            && $this->writer !== null
            && $this->connection->isConnected()
            && $this->connection->getPdo() === $this->writer;
    }

    private function promoteAfterCommitCallbacks(int $fromLevel, int $toLevel): void
    {
        $callbacks = $this->afterCommitCallbacks[$fromLevel] ?? [];
        unset($this->afterCommitCallbacks[$fromLevel]);
        if ($callbacks !== []) {
            $this->afterCommitCallbacks[$toLevel] = [...($this->afterCommitCallbacks[$toLevel] ?? []), ...$callbacks];
        }
    }

    /** @param callable():void $callback */
    private function queueAfterCommit(callable $callback, bool $cacheInvalidation): void
    {
        if ($this->level === 0) {
            $callback();

            return;
        }
        $this->afterCommitCallbacks[$this->level][] = ['callback' => $callback, 'cacheInvalidation' => $cacheInvalidation];
    }

    /** @throws TransactionException */
    private function readOnlyDriver(): PostgreSQLDriver
    {
        $driver = $this->connection->getDriver();
        if (!$driver instanceof PostgreSQLDriver) {
            throw TransactionException::beginFailed('Verified read-only transactions require PostgreSQL.');
        }
        if ($this->level !== 0) {
            throw TransactionException::nestedTransactionError($this->level, 'Read-only mode requires a top-level transaction.');
        }

        return $driver;
    }

    /** @throws Throwable */
    private function recoverAmbiguousCommit(Throwable $error): never
    {
        $callbacks = $this->drainAfterCommitCallbacks();
        $primary = TransactionException::failed($error);

        try {
            $this->rollBack();
        } catch (Throwable $rollbackFailure) {
            $primary = TransactionException::rollbackAlsoFailed($error, $rollbackFailure);
        }
        $this->discardAmbiguousCommit($primary, $callbacks);
    }

    /**
     * Recover failed attempts without replaying or masking an uncertain COMMIT.
     * @throws \Throwable
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     */
    private function recoverFailedAttempt(?\stdClass $token, bool $committing, Throwable $e): void
    {
        if ($token === null) {
            return;
        }
        if (!$this->inTransaction()) {
            throw $e;
        }
        if (!$this->ownsFrame($token)) {
            throw TransactionException::ownershipLost($e);
        }

        if ($committing && $this->level === 1) {
            $this->recoverAmbiguousCommit($e);
        }

        try {
            $this->rollBack();
        } catch (Throwable $rollbackFailure) {
            $this->connection->disconnect();

            throw TransactionException::rollbackAlsoFailed($e, $rollbackFailure);
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function releaseSavepoint(int $level): void
    {
        if (!$this->connection->getCapabilities()->supportsSavepoints) {
            throw TransactionException::failed(new \LogicException('Nested transactions require driver savepoint support.'));
        }
        $sql = DriverProfile::releaseSavepointSql($this->connection->getDriverName(), $this->savepointName($level));
        if ($sql !== null) {
            $this->executeSavepoint($sql);
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function rollbackToSavepoint(int $level): void
    {
        if (!$this->connection->getCapabilities()->supportsSavepoints) {
            throw TransactionException::failed(new \LogicException('Nested transactions require driver savepoint support.'));
        }
        $this->executeSavepoint(DriverProfile::rollbackToSavepointSql($this->connection->getDriverName(), $this->savepointName($level)));
    }

    /**
     * @param list<array{callback:callable():void,cacheInvalidation:bool}> $callbacks
     * @throws \Throwable
     */
    private function runAfterCommitCallbacks(array $callbacks, bool $ambiguous = false): void
    {
        $firstFailure = null;
        foreach ($callbacks as $entry) {
            if ($ambiguous && !$entry['cacheInvalidation']) {
                continue;
            }

            try {
                $entry['callback']();
            } catch (Throwable $exception) {
                $firstFailure ??= $exception;
            }
        }
        if ($firstFailure instanceof Throwable) {
            throw $firstFailure;
        }
    }

    /** @throws TransactionException */
    private function savepointName(int $level): string
    {
        return $this->savepoints[$level] ?? throw TransactionException::savepointNotFound((string) $level);
    }

    private function transactionDurationMs(): float
    {
        return $this->startedAt === null ? 0.0 : (microtime(true) - $this->startedAt) * 1_000.0;
    }
}
