<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection\Concerns;

use Generator;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Exceptions\QueryException;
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
     * @var array<int,PDOStatement>
     */
    private array $activeStatementCursors = [];

    private int $activeStreamIterators = 0;

    private bool $poolManaged = false;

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
     * Stream without a full client-side result buffer where the driver supports it.
     *
     * MySQL and MariaDB temporarily disable PDO-MySQL buffering. PostgreSQL uses
     * a transaction-scoped server cursor. SQLite delegates to incremental fetch().
     * Microsoft SQL Server uses PDO_SQLSRV's default forward-only cursor, which
     * fetches rows incrementally without a client-side result buffer.
     *
     * @param array<int|string,mixed> $bindings
     * @return Generator<mixed>
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public function unbufferedStream(
        string $sql,
        array $bindings = [],
        ?int $fetchMode = null,
        int $fetchSize = 1000,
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
            ),
            'pgsql' => $this->postgresUnbufferedStream(
                $sql,
                $bindings,
                $fetchMode,
                $fetchSize,
                $runwireBinding,
                $reuseGeneration,
            ),
            'mssql', 'sqlite' => $this->streamGenerator(
                $sql,
                $bindings,
                $fetchMode,
                $runwireBinding,
                $reuseGeneration,
            ),
            default => throw ConnectionException::invalidConfiguration(
                "Driver [{$this->getDriverName()}] has no declared unbuffered streaming strategy.",
            ),
        };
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
     * @return array{0:PDO|null,1:bool}
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function declarePostgresStreamCursor(string $cursor, string $sql, array $bindings): array
    {
        $finalSql = $this->prepareSqlForExecution($sql, $bindings);
        if ($this->pretending) {
            $this->recordPretendExecution($sql, $bindings);

            return [null, false];
        }
        $declareSql = "DECLARE {$cursor} NO SCROLL CURSOR FOR {$finalSql}";

        return $this->executeWithRetry(
            $sql,
            $bindings,
            false,
            function (PDO $pdo) use ($declareSql, $bindings): array {
                $ownsTransaction = !$pdo->inTransaction();

                if ($ownsTransaction && !$pdo->beginTransaction()) {
                    throw new PDOException('Unable to start PostgreSQL cursor transaction.');
                }

                try {
                    $statement = $pdo->prepare($declareSql);
                    if (!$statement instanceof PDOStatement) {
                        throw new PDOException('Unable to prepare PostgreSQL server cursor.');
                    }

                    $this->executePreparedStatement($statement, $bindings)->closeCursor();
                } catch (Throwable $exception) {
                    $this->rollbackCursorDeclaration($pdo, $ownsTransaction);

                    throw $exception;
                }

                return [$pdo, $ownsTransaction];
            },
        );
    }

    /**
     * @param array{
     *   runtime:\Infocyph\Runwire\RuntimeContext,
     *   request:?\Infocyph\Runwire\RequestContext,
     *   scope:?\Infocyph\Runwire\Coroutine\CoroutineScope
     * }|null $runwireBinding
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
    ): Generator {
        $this->assertStreamGeneration($reuseGeneration);
        $pdo = $this->runWithRunwireBinding(
            $runwireBinding,
            fn(): PDO => $this->getReadPdo(),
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
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function openStreamStatement(string $sql, array $bindings, ?array $runwireBinding): PDOStatement
    {
        if ($runwireBinding === null) {
            return $this->execute($sql, $bindings);
        }

        return $this->runWithRunwireBinding(
            $runwireBinding,
            fn(): PDOStatement => $this->execute($sql, $bindings),
        );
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
     */
    private function postgresUnbufferedStream(
        string $sql,
        array $bindings,
        ?int $fetchMode,
        int $fetchSize,
        ?array $runwireBinding,
        int $reuseGeneration,
    ): Generator {
        $cursor = $this->nextPostgresStreamCursor();
        $startedAt = microtime(true);
        $pdo = null;
        $ownsTransaction = false;
        $failed = false;
        $this->activeStreamIterators++;

        try {
            $this->assertStreamGeneration($reuseGeneration);
            [$pdo, $ownsTransaction] = $this->runWithRunwireBinding(
                $runwireBinding,
                fn(): array => $this->declarePostgresStreamCursor($cursor, $sql, $bindings),
            );

            if (!$pdo instanceof PDO) {
                return;
            }

            while (true) {
                $this->assertStreamGeneration($reuseGeneration);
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
                    $this->runWithRunwireBinding(
                        $runwireBinding,
                        function () use ($startedAt): void {
                            $this->assertQueryCheckpoint($startedAt);
                        },
                    );

                    yield $row;
                }

                if (\count($rows) < $fetchSize) {
                    break;
                }
            }
        } catch (PDOException $exception) {
            $failed = true;

            throw ConnectionException::queryFailed($sql, $exception->getMessage());
        } finally {
            if ($pdo instanceof PDO) {
                $this->closePostgresStreamCursor($pdo, $cursor, $ownsTransaction, $failed);
            }

            $this->activeStreamIterators = max(0, $this->activeStreamIterators - 1);
        }
    }

    private function releaseStreamStatement(?PDOStatement $statement, ?int $statementId): void
    {
        if ($statementId !== null) {
            unset($this->activeStatementCursors[$statementId]);
        }

        if ($statement instanceof PDOStatement) {
            $statement->closeCursor();
        }

        $this->activeStreamIterators = max(0, $this->activeStreamIterators - 1);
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
    ): Generator {
        $startedAt = microtime(true);
        $statement = null;
        $statementId = null;
        $this->activeStreamIterators++;

        try {
            $this->assertStreamGeneration($reuseGeneration);
            $statement = $this->openStreamStatement($sql, $bindings, $runwireBinding);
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
            }
        } finally {
            $this->releaseStreamStatement($statement, $statementId);
        }
    }
}
