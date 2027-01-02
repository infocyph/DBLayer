<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection\Concerns;

use Generator;
use Infocyph\DBLayer\Connection\LockingReadScope;
use Infocyph\DBLayer\Connection\PoolSessionBaseline;
use Infocyph\DBLayer\Connection\PostgresCursorState;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Exceptions\QueryException;
use Infocyph\DBLayer\Query\Core\CompiledQuery;
use Infocyph\DBLayer\Query\Core\QueryType;
use PDO;
use Pdo\Mysql;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * Driver-specific streaming implementations with explicit memory guarantees.
 */
trait ConnectionStreaming
{
    /**
     * Active streaming cursor statements keyed by object id.
     *
     * @var array<int,PDOStatement<mixed>>
     */
    private array $activeStatementCursors = [];

    private int $activeStreamIterators = 0;

    private bool $poolManaged = false;

    private ?PoolSessionBaseline $poolSessionBaseline = null;

    private int $postgresStreamCursorSequence = 0;

    private int $runtimeReuseGeneration = 0;

    /**
     * Mark this connection as pool-owned so stream cursors participate in lease fencing.
     *
     * @internal
     */
    public function markPoolManaged(): void
    {
        $this->poolManaged = true;
        $this->poolSessionBaseline ??= new PoolSessionBaseline();
    }

    /**
     * Stream query rows lazily without buffering via fetchAll().
     *
     * @param array<int|string,mixed> $bindings
     * @return Generator<mixed>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function stream(string $sql, array $bindings = [], ?int $fetchMode = null): Generator
    {
        $reuseGeneration = $this->runtimeReuseGeneration;

        $runwireBinding = $this->runwireBinding();
        if ($runwireBinding === null && !$this->queryBudgetActive) {
            return $this->streamFastGenerator(
                $sql,
                $bindings,
                $fetchMode,
                $this->poolManaged ? $reuseGeneration : null,
            );
        }

        return $this->streamGenerator(
            $sql,
            $bindings,
            $fetchMode,
            $runwireBinding,
            $reuseGeneration,
        );
    }

    /**
     * Open a structured SELECT stream without discarding compiled locking intent.
     *
     * @internal
     * @return Generator<mixed>
     * @throws \Throwable
     */
    public function streamCompiled(CompiledQuery $query, ?int $fetchMode = null, ?int $fetchSize = null): Generator
    {
        if ($query->readPosition !== null) {
            throw ConnectionException::invalidConfiguration('Explicit replica positions and writer preferences require a materialized SELECT.');
        }
        if ($query->type !== QueryType::SELECT) {
            throw ConnectionException::invalidConfiguration('Compiled streams require a SELECT query.');
        }
        $scope = $query->lockingRead ? new LockingReadScope($this->pdo, $this->managedTransactionToken()) : null;
        if ($fetchSize !== null) {
            return $this->unbufferedStreamWithIntent($query->sql, $query->bindings, $fetchMode, $fetchSize, $scope);
        }
        if (!$query->lockingRead) {
            return $this->stream($query->sql, $query->bindings, $fetchMode);
        }

        return $this->streamGenerator(
            $query->sql,
            $query->bindings,
            $fetchMode,
            $this->runwireBinding(),
            $this->runtimeReuseGeneration,
            $scope,
        );
    }

    /**
     * Stream without a full client-side result buffer where the driver supports it.
     *
     * MySQL and MariaDB temporarily disable PDO-MySQL buffering. PostgreSQL uses
     * a transaction-scoped server cursor. SQLite delegates to incremental fetch().
     * Microsoft SQL Server uses PDO_SQLSRV's default forward-only cursor, which
     * fetches rows incrementally without a client-side result buffer.
     *
     * @param array<int|string,mixed> $bindings
     *
     * @return Generator<mixed>
     *
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException|\LogicException|\Infocyph\DBLayer\Exceptions\SecurityException|\Throwable
     */
    public function unbufferedStream(
        string $sql,
        array $bindings = [],
        ?int $fetchMode = null,
        int $fetchSize = 1000,
    ): Generator {
        return $this->unbufferedStreamWithIntent($sql, $bindings, $fetchMode, $fetchSize, null);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    private function assertStreamGeneration(int $reuseGeneration): void
    {
        if ($reuseGeneration !== $this->runtimeReuseGeneration) {
            throw ConnectionException::invalidConfiguration(
                'Deferred database iterator outlived its connection lease.',
            );
        }
    }

    private function closeActiveStatementCursors(): void
    {
        foreach ($this->activeStatementCursors as $statement) {
            try {
                $statement->closeCursor();
            } catch (Throwable) {
                // Pool release will discard the wrapper after an active iterator.
            }
        }

        $this->activeStatementCursors = [];
    }

    private function closePostgresStreamCursor(
        PDO $pdo,
        string $cursor,
        bool $ownsTransaction,
        bool $failed,
    ): void {
        if ($pdo->inTransaction()) {
            try {
                $pdo->exec("CLOSE {$cursor}");
            } catch (PDOException) {
                $failed = true;
            }
        }

        if (!$ownsTransaction || !$pdo->inTransaction()) {
            return;
        }

        if ($failed) {
            $pdo->rollBack();

            return;
        }

        $pdo->commit();
    }

    /**
     * @param array<int|string,mixed> $bindings
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function declarePostgresStreamCursor(string $cursor, string $sql, array $bindings, ?LockingReadScope $scope, PostgresCursorState $state): void
    {
        $finalSql = $this->prepareSqlForExecution($sql, $bindings);
        if ($this->pretending) {
            $this->recordPretendExecution($sql, $bindings);

            return;
        }
        $declareSql = "DECLARE {$cursor} NO SCROLL CURSOR FOR {$finalSql}";

        $this->executeWithRetry(
            $sql,
            $bindings,
            false,
            function (PDO $pdo) use ($declareSql, $bindings, $scope, $state): void {
                $scope?->assertSelected($pdo, $this->pdo, $this->managedTransactionToken());
                $ownsTransaction = !$pdo->inTransaction();

                try {
                    if ($ownsTransaction && !$pdo->beginTransaction()) {
                        throw new PDOException('Unable to start PostgreSQL cursor transaction.');
                    }

                    $statement = $pdo->prepare($declareSql);
                    if (!$statement instanceof PDOStatement) {
                        throw new PDOException('Unable to prepare PostgreSQL server cursor.');
                    }

                    $this->executePreparedStatement($statement, $bindings)->closeCursor();
                } catch (Throwable $exception) {
                    $this->rollbackCursorDeclaration($pdo, $ownsTransaction);
                    if ($scope !== null && $exception instanceof PDOException) {
                        throw $this->nonReplayableQueryFailure($declareSql, $bindings, $exception);
                    }

                    throw $exception;
                }

                $state->pdo = $pdo;
                $state->ownsTransaction = $ownsTransaction;
            },
            forceWriter: $scope !== null,
        );
    }

    /**
     * @param array{
     *   runtime:\Infocyph\Runwire\RuntimeContext,
     *   request:?\Infocyph\Runwire\RequestContext,
     *   scope:?\Infocyph\Runwire\Coroutine\CoroutineScope
     * }|null $runwireBinding
     * @param PDOStatement<mixed> $statement
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     */
    private function fetchStreamRow(
        PDOStatement $statement,
        int $mode,
        float $startedAt,
        ?array $runwireBinding,
    ): mixed {
        if ($runwireBinding !== null) {
            return $this->runWithRunwireBinding(
                $runwireBinding,
                function () use ($statement, $mode, $startedAt): mixed {
                    $this->assertQueryCheckpoint($startedAt);
                    $row = $statement->fetch($mode);
                    $this->assertQueryCheckpoint($startedAt);

                    return $row;
                },
            );
        }

        if ($this->queryBudgetActive) {
            $this->assertQueryCheckpoint($startedAt);
        }

        $row = $statement->fetch($mode);

        if ($this->queryBudgetActive) {
            $this->assertQueryCheckpoint($startedAt);
        }

        return $row;
    }

    /**
     * @param array{
     *   runtime:\Infocyph\Runwire\RuntimeContext,
     *   request:?\Infocyph\Runwire\RequestContext,
     *   scope:?\Infocyph\Runwire\Coroutine\CoroutineScope
     * }|null $runwireBinding
     * @param array<int|string,mixed> $bindings
     * @return Generator<mixed>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function mysqlUnbufferedStream(
        string $sql,
        array $bindings,
        ?int $fetchMode,
        ?array $runwireBinding,
        int $reuseGeneration,
        ?LockingReadScope $scope,
    ): Generator {
        $this->assertStreamGeneration($reuseGeneration);
        $this->pinLockingStream($scope);
        $pdo = $this->runWithRunwireBinding(
            $runwireBinding,
            fn(): PDO => $scope !== null ? $this->getPdo() : $this->getReadPdo(),
        );
        $attribute = Mysql::ATTR_USE_BUFFERED_QUERY;
        $wasBuffered = (bool) $pdo->getAttribute($attribute);
        $pdo->setAttribute($attribute, false);

        try {
            yield from $this->streamGenerator(
                $sql,
                $bindings,
                $fetchMode,
                $runwireBinding,
                $reuseGeneration,
                $scope,
            );
        } finally {
            $pdo->setAttribute($attribute, $wasBuffered);
        }
    }

    private function nextPostgresStreamCursor(): string
    {
        $this->postgresStreamCursorSequence++;

        return 'dblayer_stream_' . $this->postgresStreamCursorSequence;
    }

    /**
     * @param array<int|string,mixed> $bindings
     * @param array{
     *   runtime:\Infocyph\Runwire\RuntimeContext,
     *   request:?\Infocyph\Runwire\RequestContext,
     *   scope:?\Infocyph\Runwire\Coroutine\CoroutineScope
     * }|null $runwireBinding
     * @return PDOStatement<mixed>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function openStreamStatement(string $sql, array $bindings, ?array $runwireBinding, ?LockingReadScope $scope): PDOStatement
    {
        if ($scope !== null) {
            return $this->runWithRunwireBinding(
                $runwireBinding,
                fn(): PDOStatement => $this->executeTypedStatement($sql, $bindings, false, forceWriter: true, scope: $scope),
            );
        }
        if ($runwireBinding === null) {
            return $this->execute($sql, $bindings);
        }

        return $this->runWithRunwireBinding(
            $runwireBinding,
            fn(): PDOStatement => $this->execute($sql, $bindings),
        );
    }

    /** @throws Throwable */
    private function pinLockingStream(?LockingReadScope $scope): void
    {
        if ($scope === null) {
            return;
        }
        $scope->assertCurrent($this->pdo, $this->managedTransactionToken());
        if (!$this->pretending) {
            $scope->pin($this->getPdo(), $this->managedTransactionToken());
        }
    }

    /**
     * @param array{
     *   runtime:\Infocyph\Runwire\RuntimeContext,
     *   request:?\Infocyph\Runwire\RequestContext,
     *   scope:?\Infocyph\Runwire\Coroutine\CoroutineScope
     * }|null $runwireBinding
     * @param array<int|string,mixed> $bindings
     * @return Generator<mixed>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws Throwable
     */
    private function postgresUnbufferedStream(
        string $sql,
        array $bindings,
        ?int $fetchMode,
        int $fetchSize,
        ?array $runwireBinding,
        int $reuseGeneration,
        ?LockingReadScope $scope,
    ): Generator {
        $cursor = $this->nextPostgresStreamCursor();
        $startedAt = microtime(true);
        $state = new PostgresCursorState();
        $failed = false;
        $this->activeStreamIterators++;

        try {
            $this->assertStreamGeneration($reuseGeneration);
            $this->pinLockingStream($scope);
            $this->runWithRunwireBinding(
                $runwireBinding,
                fn() => $this->declarePostgresStreamCursor($cursor, $sql, $bindings, $scope, $state),
            );
            $pdo = $state->pdo;

            if (!$pdo instanceof PDO) {
                return;
            }

            while (true) {
                $this->assertStreamGeneration($reuseGeneration);
                $scope?->assertCurrent($this->pdo, $this->managedTransactionToken());
                $rows = $this->runWithRunwireBinding(
                    $runwireBinding,
                    function () use ($pdo, $cursor, $fetchSize, $fetchMode, $startedAt): array {
                        $this->assertQueryCheckpoint($startedAt);
                        $statement = $pdo->query("FETCH FORWARD {$fetchSize} FROM {$cursor}");
                        if (!$statement instanceof PDOStatement) {
                            throw new PDOException('Unable to fetch from PostgreSQL server cursor.');
                        }

                        $rows = $this->fetchAllRows($statement, $fetchMode ?? $this->fetchMode);
                        $statement->closeCursor();
                        $this->assertQueryCheckpoint($startedAt);

                        return $rows;
                    },
                );

                foreach ($rows as $row) {
                    $this->assertStreamGeneration($reuseGeneration);
                    $scope?->assertCurrent($this->pdo, $this->managedTransactionToken());
                    $this->runWithRunwireBinding(
                        $runwireBinding,
                        function () use ($startedAt): void {
                            $this->assertQueryCheckpoint($startedAt);
                        },
                    );

                    yield $row;
                    $scope?->assertCurrent($this->pdo, $this->managedTransactionToken());
                }

                if (\count($rows) < $fetchSize) {
                    break;
                }
            }
        } catch (PDOException $exception) {
            $failed = true;

            throw ConnectionException::queryFailed($sql, $exception->getMessage(), $exception);
        } catch (Throwable $exception) {
            $failed = true;

            throw $exception;
        } finally {
            $this->releasePostgresStream($state->pdo, $cursor, $state->ownsTransaction, $failed, $scope);
        }
    }

    /** @throws Throwable */
    private function releasePostgresStream(?PDO $pdo, string $cursor, bool $ownsTransaction, bool $failed, ?LockingReadScope $scope): void
    {
        try {
            if ($pdo !== null && ($scope === null || $scope->matches($this->pdo, $this->managedTransactionToken()))) {
                $this->closePostgresStreamCursor($pdo, $cursor, $ownsTransaction, $failed);
            }
        } catch (Throwable $cleanup) {
            if (!$failed) {
                throw $cleanup;
            }
        } finally {
            $this->activeStreamIterators = max(0, $this->activeStreamIterators - 1);
        }
    }

    /** @param PDOStatement<mixed>|null $statement */
    private function releaseStreamStatement(?PDOStatement $statement, ?int $statementId): void
    {
        if ($statementId !== null) {
            unset($this->activeStatementCursors[$statementId]);
        }

        try {
            $statement?->closeCursor();
        } finally {
            $this->activeStreamIterators = max(0, $this->activeStreamIterators - 1);
        }
    }

    private function rollbackCursorDeclaration(PDO $pdo, bool $ownsTransaction): void
    {
        if (!$ownsTransaction) {
            return;
        }

        try {
            $pdo->rollBack();
        } catch (Throwable) {
            // Preserve the declaration failure that triggered cleanup.
        }
    }

    /**
     * @param array<int|string,mixed> $bindings
     * @return Generator<mixed>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function streamFastGenerator(
        string $sql,
        array $bindings,
        ?int $fetchMode,
        ?int $reuseGeneration,
    ): Generator {
        if ($reuseGeneration !== null && $reuseGeneration !== $this->runtimeReuseGeneration) {
            throw ConnectionException::invalidConfiguration(
                'Deferred database iterator outlived its connection lease.',
            );
        }

        $startedAt = microtime(true);
        $statement = $this->execute($sql, $bindings);
        $statementId = spl_object_id($statement);
        $this->activeStatementCursors[$statementId] = $statement;
        $mode = $fetchMode ?? $this->fetchMode;
        $sqlServerBigIntColumns = $this->getDriverName() === 'mssql'
            ? $this->sqlServerBigIntColumns($statement)
            : [];

        try {
            while (true) {
                if ($this->queryBudgetActive) {
                    $this->assertQueryCheckpoint($startedAt);
                }

                $row = $statement->fetch($mode);

                if ($this->queryBudgetActive) {
                    $this->assertQueryCheckpoint($startedAt);
                }

                if ($row === false) {
                    break;
                }

                yield $sqlServerBigIntColumns !== []
                    ? $this->normalizeSqlServerRow($row, $sqlServerBigIntColumns)
                    : $row;
            }
        } finally {
            unset($this->activeStatementCursors[$statementId]);
            $statement->closeCursor();
        }
    }

    /**
     * @param array<int|string,mixed> $bindings
     * @param array{
     *   runtime:\Infocyph\Runwire\RuntimeContext,
     *   request:?\Infocyph\Runwire\RequestContext,
     *   scope:?\Infocyph\Runwire\Coroutine\CoroutineScope
     * }|null $runwireBinding
     * @return Generator<mixed>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function streamGenerator(
        string $sql,
        array $bindings,
        ?int $fetchMode,
        ?array $runwireBinding,
        int $reuseGeneration,
        ?LockingReadScope $scope = null,
    ): Generator {
        $startedAt = microtime(true);
        $statement = null;
        $statementId = null;
        $this->activeStreamIterators++;

        try {
            $this->assertStreamGeneration($reuseGeneration);
            $this->pinLockingStream($scope);
            $statement = $this->openStreamStatement($sql, $bindings, $runwireBinding, $scope);
            $scope?->assertCurrent($this->pdo, $this->managedTransactionToken());
            $statementId = spl_object_id($statement);
            $this->activeStatementCursors[$statementId] = $statement;
            $mode = $fetchMode ?? $this->fetchMode;
            $sqlServerBigIntColumns = $this->getDriverName() === 'mssql'
                ? $this->sqlServerBigIntColumns($statement)
                : [];

            while (true) {
                $row = $this->fetchStreamRow(
                    $statement,
                    $mode,
                    $startedAt,
                    $runwireBinding,
                );

                if ($row === false) {
                    break;
                }

                yield $sqlServerBigIntColumns !== []
                    ? $this->normalizeSqlServerRow($row, $sqlServerBigIntColumns)
                    : $row;

                $this->assertStreamGeneration($reuseGeneration);
                $scope?->assertCurrent($this->pdo, $this->managedTransactionToken());
            }
        } finally {
            $this->releaseStreamStatement($statement, $statementId);
        }
    }

    /**
     * @param array<int|string,mixed> $bindings
     *
     * @return Generator<mixed>
     *
     * @throws QueryException
     * @throws ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException|\LogicException|\Infocyph\DBLayer\Exceptions\SecurityException|\Throwable
     */
    private function unbufferedStreamWithIntent(
        string $sql,
        array $bindings,
        ?int $fetchMode,
        int $fetchSize,
        ?LockingReadScope $scope,
    ): Generator {
        if ($fetchSize <= 0) {
            throw QueryException::invalidLimit($fetchSize);
        }

        $runwireBinding = $this->runwireBinding();
        $reuseGeneration = $this->runtimeReuseGeneration;

        return match ($this->getDriverName()) {
            'mysql', 'mariadb' => $this->mysqlUnbufferedStream(
                $sql,
                $bindings,
                $fetchMode,
                $runwireBinding,
                $reuseGeneration,
                $scope,
            ),
            'pgsql' => $this->postgresUnbufferedStream(
                $sql,
                $bindings,
                $fetchMode,
                $fetchSize,
                $runwireBinding,
                $reuseGeneration,
                $scope,
            ),
            'mssql', 'sqlite' => $this->streamGenerator(
                $sql,
                $bindings,
                $fetchMode,
                $runwireBinding,
                $reuseGeneration,
                $scope,
            ),
            default => throw ConnectionException::invalidConfiguration(
                "Driver [{$this->getDriverName()}] has no declared unbuffered streaming strategy.",
            ),
        };
    }
}
