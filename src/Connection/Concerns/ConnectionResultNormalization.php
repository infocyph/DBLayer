<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection\Concerns;

use Infocyph\DBLayer\Connection\AtomicClaimScope;
use Infocyph\DBLayer\Connection\LockingReadScope;
use Infocyph\DBLayer\Connection\ReadReplicaSessionPolicy;
use Infocyph\DBLayer\Driver\MySQLFamily\AbstractMySqlFamilyDriver;
use Infocyph\DBLayer\Driver\SQLServer\SQLServerDriver;
use Infocyph\DBLayer\Driver\Support\DriverProfile;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Query\Core\CompiledQuery;
use Infocyph\DBLayer\Query\Core\DriverResult;
use Infocyph\DBLayer\Query\Core\QueryType;
use Infocyph\DBLayer\Query\Core\SqlOrigin;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/** Normalize compiled execution results and vendor-specific result types. */
trait ConnectionResultNormalization
{
    /**
     * Capture the PostgreSQL primary's flushed WAL position after commit.
     * @throws Throwable
     */
    public function replicaPosition(): string
    {
        if ($this->getDriverName() !== 'pgsql' || $this->inTransaction()) {
            throw ConnectionException::invalidConfiguration('A replica position requires an idle PostgreSQL writer.');
        }

        return ReadReplicaSessionPolicy::postgresPosition($this->getPdo());
    }

    /**
     * Run a compiled query (new pipeline: QueryPayload → CompiledQuery → DriverResult).
     *
     * Compiled queries use QueryType-aware typed execution so read/write routing
     * does not rely on SQL string reclassification. This still preserves the
     * centralized execution path for security checks, retry policy, lifecycle
     * events, telemetry/performance tracking, and pretend mode behavior.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function runCompiled(CompiledQuery $query): DriverResult
    {
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            return $this->runWithRunwireBinding($binding, fn(): DriverResult => $this->runCompiled($query));
        }

        $type = $query->type;
        if ($query->claimTable !== null) {
            return $this->runAtomicClaim($query, $query->claimTable);
        }

        if ($type === QueryType::SELECT) {
            $rows = $this->compiledSelectRows($query);

            return new DriverResult(array_values($rows), count($rows));
        }

        if ($type === QueryType::INSERT) {
            $statement = $this->executeKnownType(
                $query->sql,
                $query->bindings,
                QueryType::INSERT,
                $query->origin,
            );
            $rowCount = $statement->rowCount();
            $rows = null;

            if ($statement->columnCount() > 0) {
                /** @var list<array<string,mixed>> $returned */
                $returned = array_values($this->fetchAllRows($statement, $this->fetchMode));
                $rows = $returned;
            }

            return new DriverResult($rows, $rowCount);
        }

        if ($type === QueryType::UPDATE) {
            $rowCount = $this->executeKnownType(
                $query->sql,
                $query->bindings,
                QueryType::UPDATE,
                $query->origin,
            )->rowCount();

            return new DriverResult(null, $rowCount);
        }

        if ($type === QueryType::DELETE) {
            $rowCount = $this->executeKnownType(
                $query->sql,
                $query->bindings,
                QueryType::DELETE,
                $query->origin,
            )->rowCount();

            return new DriverResult(null, $rowCount);
        }

        $this->executeKnownType($query->sql, $query->bindings, $type, $query->origin);

        return new DriverResult(null, 0);
    }

    /**
     * Run a query and return the first column from the first row.
     *
     * @param array<int|string,mixed> $bindings
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function scalar(string $sql, array $bindings = []): mixed
    {
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            return $this->runWithRunwireBinding($binding, fn(): mixed => $this->scalar($sql, $bindings));
        }

        $this->assertExpectedQueryType($sql, QueryType::SELECT);
        $statement = $this->executeKnownType($sql, $bindings, QueryType::SELECT);
        // Execution observers can change the fetch mode before the result is read.
        $mode = $this->fetchMode;

        if ($this->getDriverName() === 'mssql' || !in_array($mode, [PDO::FETCH_ASSOC, PDO::FETCH_NUM, PDO::FETCH_BOTH], true)) {
            $row = $this->fetchAllRows($statement, $mode)[0] ?? null;
        } else {
            try {
                $row = $statement->fetch($mode);
            } catch (Throwable $failure) {
                $this->closeFailedStatement($statement);

                throw $failure;
            }
            $statement->closeCursor();
        }

        if (!is_array($row) || $row === []) {
            return null;
        }

        return $row[array_key_first($row)];
    }

    /**
     * @return array<int,array<string,mixed>>
     * @throws Throwable
     */
    private function compiledSelectRows(CompiledQuery $query): array
    {
        $position = $query->readPosition;
        if (!$this->pretending && !$query->lockingRead && $position !== null && $position !== '') {
            // The native barrier changes routing only. Preserve the ordinary fetch mode.
            /** @var array<int,array<string,mixed>> $rows */
            $rows = $this->fetchAllRows($this->statementAtPosition($query, $position), $this->fetchMode);

            return $rows;
        }

        return $this->fetchAllFromKnownTypeStatement(
            $query->sql,
            $query->bindings,
            QueryType::SELECT,
            $query->origin,
            $query->lockingRead || $position !== null,
        );
    }

    /**
     * @param array<int|string,mixed> $bindings
     * @return PDOStatement<mixed>
     * @throws Throwable
     */
    private function executeScopedLockingStatement(string $sql, string $finalSql, array $bindings, LockingReadScope $scope): PDOStatement
    {
        try {
            $statement = $this->executeWithRetry(
                $finalSql,
                $bindings,
                false,
                function (PDO $pdo) use ($sql, $finalSql, $bindings, $scope): PDOStatement {
                    $scope->assertSelected($pdo, $this->pdo, $this->managedTransactionToken());

                    try {
                        $statement = $this->runStatement($pdo, $finalSql, $bindings, true, $sql);
                    } catch (PDOException $failure) {
                        throw $this->nonReplayableQueryFailure($finalSql, $bindings, $failure);
                    }
                    $scope->retainStatement($statement);

                    return $statement;
                },
                forceWriter: true,
            );
            $scope->assertCurrent($this->pdo, $this->managedTransactionToken());
            $scope->releaseStatement();

            return $statement;
        } catch (Throwable $failure) {
            $scope->closeRetainedStatement();

            throw $failure;
        }
    }

    /**
     * Execute statement using known read/write intent.
     *
     * @param array<int|string,mixed> $bindings
     * @return PDOStatement<mixed>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function executeTypedStatement(
        string $sql,
        array $bindings,
        bool $isWrite,
        SqlOrigin $origin = SqlOrigin::RAW,
        bool $forceWriter = false,
        ?LockingReadScope $scope = null,
    ): PDOStatement {
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            return $this->runWithRunwireBinding($binding, fn(): PDOStatement => $this->executeTypedStatement($sql, $bindings, $isWrite, $origin, $forceWriter, $scope));
        }

        $finalSql = $this->prepareSqlForExecution($sql, $bindings, $origin);
        if ($origin === SqlOrigin::RAW) {
            $this->observeRawSessionChange($sql);
        }
        if ($this->pretending) {
            $this->recordPretendExecution($finalSql, $bindings);

            return $this->createPretendStatement($isWrite);
        }

        if ($forceWriter) {
            $scope ??= new LockingReadScope($this->pdo, $this->managedTransactionToken());
            $this->pinLockingStream($scope);

            return $this->executeScopedLockingStatement($sql, $finalSql, $bindings, $scope);
        }

        return $this->executeWithRetry(
            $finalSql,
            $bindings,
            $isWrite,
            fn(PDO $pdo): PDOStatement => $this->runStatement($pdo, $finalSql, $bindings, $isWrite, $sql),
        );
    }

    /**
     * @param PDOStatement<mixed> $statement
     * @return array<array-key,mixed>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    private function fetchAllRows(PDOStatement $statement, int $fetchMode): array
    {
        $rows = $statement->fetchAll($fetchMode);

        if ($this->getDriverName() !== 'mssql' || $rows === []) {
            return $rows;
        }

        $columns = $this->sqlServerBigIntColumns($statement);

        return array_map(fn(mixed $row): mixed => $this->normalizeSqlServerRow($row, $columns), $rows);
    }

    /**
     * Consume the native claim outcome before observers can reuse the statement.
     * @param PDOStatement<mixed> $statement
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Throwable
     */
    private function nativeClaimAffectedRows(PDOStatement $statement): int
    {
        try {
            $affected = match ($this->getDriverName()) {
                'mssql' => $this->sqlServerClaimAffectedRows($statement),
                'sqlite' => $statement->columnCount() === 0 ? $statement->rowCount() : match ($statement->fetchAll(PDO::FETCH_NUM)) {
                    [[0]], [['0']] => 0,
                    [[1]], [['1']] => 1,
                    default => throw ConnectionException::invalidConfiguration('Unexpected SQLite atomic claim count.'),
                },
                default => $statement->rowCount(),
            };
        } catch (Throwable $failure) {
            $this->closeFailedStatement($statement);

            throw $failure;
        }
        $statement->closeCursor();

        return $this->validateClaimAffectedRows($affected);
    }

    /** @param array<int|string,mixed> $bindings */
    private function nonReplayableQueryFailure(string $sql, array $bindings, PDOException $failure): ConnectionException
    {
        $this->stats['errors']++;
        $this->recordPretend($sql, $bindings);

        return ConnectionException::queryFailed($sql, $failure->getMessage(), $failure);
    }

    private function normalizeSqlServerBigInt(mixed $value): mixed
    {
        if (!is_string($value) || preg_match('/\A-?(?:0|[1-9][0-9]*)\z/', $value) !== 1) {
            return $value;
        }

        $integer = (int) $value;

        return (string) $integer === $value ? $integer : $value;
    }

    /** @param array<int,string> $columns */
    private function normalizeSqlServerRow(mixed $row, array $columns): mixed
    {
        foreach ($columns as $index => $name) {
            if (is_array($row)) {
                if (array_key_exists($index, $row)) {
                    $row[$index] = $this->normalizeSqlServerBigInt($row[$index]);
                }
                if (array_key_exists($name, $row)) {
                    $row[$name] = $this->normalizeSqlServerBigInt($row[$name]);
                }
            } elseif (is_object($row) && property_exists($row, $name)) {
                $row->{$name} = $this->normalizeSqlServerBigInt($row->{$name});
            }
        }

        return $row;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Throwable
     */
    private function runAtomicClaim(CompiledQuery $query, string $claimTable): DriverResult
    {
        if ($query->type !== QueryType::INSERT || $query->claimPhysicalTable === null || $this->pretending) {
            throw ConnectionException::invalidConfiguration('Atomic claims require a real INSERT execution.');
        }

        if (!$this->getCapabilities()->supportsAtomicClaim()) {
            throw ConnectionException::invalidConfiguration('Atomic claim execution is not supported by this driver.');
        }

        $scope = new AtomicClaimScope($this->getPdo(), $this->managedTransactionToken());
        $sql = $this->prepareSqlForExecution($query->sql, $query->bindings, $query->origin);
        $affected = $this->executeWithRetry(
            $sql,
            $query->bindings,
            true,
            function (PDO $pdo) use ($query, $sql, $scope): int {
                $scope->assertCurrent($pdo, $this->pdo, $this->managedTransactionToken());
                if ($pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
                    throw ConnectionException::invalidConfiguration('Atomic claims require PDO exception error mode.');
                }

                if ($this->driver instanceof AbstractMySqlFamilyDriver) {
                    return $this->runStrictAtomicClaim($pdo, $query, $query->claimPhysicalTable, $sql);
                }

                if ($this->driver instanceof SQLServerDriver) {
                    return $this->runConditionalAtomicClaim($pdo, $query, $sql);
                }

                if (!DriverProfile::isNativeClaimTableEligible($pdo, $this->getDriverName(), $query->claimPhysicalTable, $query->claimTarget === [])) {
                    throw ConnectionException::invalidConfiguration('Atomic claim requires an eligible ordinary table without user triggers or rewrite rules.');
                }

                return $this->nativeClaimAffectedRows($this->runStatement($pdo, $sql, $query->bindings, true, $query->sql));
            },
            atomicClaim: true,
            claimCacheTags: $this->hasQueryCache() ? [$this->cacheTableTag($claimTable)] : [],
        );

        return new DriverResult(null, $affected);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Throwable
     */
    private function runConditionalAtomicClaim(PDO $pdo, CompiledQuery $query, string $sql): int
    {
        if (!$this->driver instanceof SQLServerDriver || $query->claimPhysicalTable === null) {
            throw ConnectionException::invalidConfiguration('Conditional claim requires a SQL Server table.');
        }

        if ($query->claimTarget === []) {
            return $this->runSqlServerAnyClaim($pdo, $query, $sql);
        }

        $typedSql = $this->driver->conditionalClaimSql($pdo, $query->claimPhysicalTable, $query->claimTarget, $sql);
        if ($typedSql === null) {
            throw ConnectionException::invalidConfiguration('Atomic claim requires an eligible ordinary table and lossless unique key values.');
        }

        // The actual typed SQL, not the pre-catalog template, owns statement identity.
        return $this->nativeClaimAffectedRows($this->runStatement($pdo, $typedSql, $query->bindings, true));
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Throwable
     */
    private function runSqlServerAnyClaim(PDO $pdo, CompiledQuery $query, string $sql): int
    {
        if (!$this->driver instanceof SQLServerDriver || $query->claimPhysicalTable === null) {
            throw ConnectionException::invalidConfiguration('Targetless claim requires a SQL Server table.');
        }

        $count = $this->driver->anyClaimTransactionCount($pdo, $query->claimPhysicalTable);
        if ($count === null) {
            throw ConnectionException::invalidConfiguration('SQL Server targetless claim requires an eligible table, no unmanaged implicit transactions, and XACT_ABORT off inside caller transactions.');
        }

        $statement = $this->prepareStatementForExecution($pdo, $sql, $query->bindings, true, $query->sql);

        try {
            $statement = $this->executePreparedStatement($statement, $query->bindings);
        } catch (PDOException $failure) {
            if (DriverProfile::isNativeUniqueFailure('mssql', $failure) && $this->driver->hasPreservedClaimTransaction($pdo, $count)) {
                return 0;
            }

            throw $failure;
        }

        return $this->nativeClaimAffectedRows($statement);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Throwable
     */
    private function runStrictAtomicClaim(PDO $pdo, CompiledQuery $query, string $physicalTable, string $sql): int
    {
        // Only an eligible native MySQL-family driver can reach this pathway.
        if (!$this->driver instanceof AbstractMySqlFamilyDriver) {
            throw ConnectionException::invalidConfiguration('Strict atomic claim requires a MySQL-family driver.');
        }

        $target = $this->driver->strictClaimTarget($pdo, $physicalTable, array_keys($query->claimTarget));
        if ($target === null) {
            throw ConnectionException::invalidConfiguration('Strict atomic claim requires a trigger-free InnoDB table with a provable requested unique key and visible catalog grants.');
        }

        $statement = $this->prepareStatementForExecution($pdo, $sql, $query->bindings, true, $query->sql);

        try {
            $statement = $this->executePreparedStatement($statement, $query->bindings);
        } catch (PDOException $failure) {
            // Only the native execution failure, not a catalog/observer/cursor
            // exception, can become an expected duplicate.
            if ($this->driver->isStrictClaimDuplicate($failure, $target)) {
                return 0;
            }

            throw $failure;
        }

        return $this->nativeClaimAffectedRows($statement);
    }

    /**
     * @param PDOStatement<mixed> $statement
     * @return array<int,string>
     */
    private function sqlServerBigIntColumns(PDOStatement $statement): array
    {
        $columns = [];

        for ($index = 0; $index < $statement->columnCount(); $index++) {
            $metadata = $statement->getColumnMeta($index);
            $declaredType = is_array($metadata) ? $this->sqlServerDeclaredType($metadata) : '';
            if (preg_match('/\Abigint(?:\s|\z)/', $declaredType) !== 1) {
                continue;
            }

            $columns[$index] = $metadata['name'];
        }

        return $columns;
    }

    /**
     * @param PDOStatement<mixed> $statement
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    private function sqlServerClaimAffectedRows(PDOStatement $statement): int
    {
        if ($statement->columnCount() !== 1) {
            throw ConnectionException::invalidConfiguration('SQL Server claim requires its native OUTPUT result.');
        }
        $rows = $statement->fetchAll(PDO::FETCH_NUM);

        return match (count($rows)) {
            0 => 0,
            1 => 1,
            default => throw ConnectionException::invalidConfiguration('Unexpected SQL Server atomic claim result count.'),
        };
    }

    /** @param array<array-key,mixed> $metadata */
    private function sqlServerDeclaredType(array $metadata): string
    {
        $declaredType = $metadata['sqlsrv:decl_type'] ?? null;

        return is_string($declaredType) ? strtolower($declaredType) : '';
    }

    /**
     * @return PDOStatement<mixed>
     * @throws Throwable
     */
    private function statementAtPosition(CompiledQuery $query, string $position): PDOStatement
    {
        if ($this->getDriverName() !== 'pgsql') {
            throw ConnectionException::invalidConfiguration('Native replica position barriers require PostgreSQL.');
        }
        $sql = $this->prepareSqlForExecution($query->sql, $query->bindings, $query->origin);

        return $this->executeWithRetry($sql, $query->bindings, false, function (PDO $pdo) use ($sql, $query, $position): PDOStatement {
            try {
                $ready = ReadReplicaSessionPolicy::atPostgresPosition($pdo, $position);
            } catch (\PDOException) {
                $ready = false;
            }

            try {
                if (!$ready) {
                    $pdo = $this->getPdo();
                    if (!ReadReplicaSessionPolicy::atPostgresPosition($pdo, $position)) {
                        throw ConnectionException::invalidConfiguration('Neither endpoint can prove the requested PostgreSQL WAL position.');
                    }
                }

                return $this->runStatement($pdo, $sql, $query->bindings, false, $query->sql);
            } catch (\PDOException $failure) {
                throw $this->nonReplayableQueryFailure($sql, $query->bindings, $failure);
            }
        });
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    private function validateClaimAffectedRows(int $affected): int
    {
        if ($affected < 0 || $affected > 1 || ($affected === 0 && $this->driver instanceof AbstractMySqlFamilyDriver)) {
            throw ConnectionException::invalidConfiguration('Unexpected native affected row count for a single-row atomic claim.');
        }

        return $affected;
    }
}
