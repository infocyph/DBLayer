<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection\Concerns;

use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Query\Core\CompiledQuery;
use Infocyph\DBLayer\Query\Core\QueryType;
use Infocyph\DBLayer\Query\Core\SqlOrigin;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\Dialect\MariaDBSchemaDialect;
use Infocyph\DBLayer\Schema\MariaDBConstraintDrop;
use Infocyph\DBLayer\Schema\MariaDBSchemaWriter;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/** Authoritative catalog and pinned schema statement execution. */
trait ConnectionSchemaOperations
{
    private ?ConnectionConfig $effectiveWriterConfig = null;

    /**
     * @internal
     * @throws Throwable
     */
    public function beginOwnedTransaction(): \stdClass
    {
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            return $this->runWithRunwireBinding($binding, fn(): \stdClass => $this->beginOwnedTransaction());
        }

        return $this->getTransactionManager()->forConnection($this)->beginOwned();
    }

    /**
     * Execute a standalone typed MariaDB CHECK drop on a private writer session.
     *
     * @internal
     * @throws Throwable
     */
    public function executeMariaDBCheckDrop(?string $namespace, string $table, string $name): void
    {
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            $this->runWithRunwireBinding($binding, fn() => $this->executeMariaDBCheckDrop($namespace, $table, $name));

            return;
        }
        if ($this->pretending || $this->getDriverName() !== 'mariadb' || $this->managedTransactionLevel() !== 0) {
            throw SchemaException::invalid('MariaDB guarded CHECK removal requires a real idle writer.');
        }
        $writer = $this->getPdo();
        $database = $namespace ?? $this->mysqlSchemaNamespace($writer);
        $sql = new MariaDBSchemaDialect()->compileDropCheck($database . '.' . $table, $name);
        $finalSql = $this->prepareSqlForExecution($sql, [], SqlOrigin::RAW);
        $this->executeWithRetry($finalSql, [], true, function (PDO $selected) use ($writer, $namespace, $database, $table, $name, $finalSql): int {
            $this->assertSchemaReadWriter($writer, $selected);

            try {
                if ($namespace === null && $this->mysqlSchemaNamespace($writer) !== $database) {
                    throw SchemaException::invalid('MariaDB guarded CHECK removal lost its original namespace.');
                }
                $isolated = $this->openMariaDBSchemaWriter($writer);

                return MariaDBConstraintDrop::execute($writer, $isolated, $database, $table, $name, $finalSql);
            } catch (PDOException $failure) {
                throw $this->nonReplayableQueryFailure($finalSql, [], $failure);
            }
        });
    }

    /**
     * Execute one compiled ledger mutation on an explicitly owned writer.
     *
     * @internal
     * @param (\Closure():void)|null $assertNamespace
     * @throws Throwable
     */
    public function executePinnedLedgerMutation(CompiledQuery $query, PDO $writer, ?\Closure $assertNamespace = null): int
    {
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            return $this->runWithRunwireBinding($binding, fn(): int => $this->executePinnedLedgerMutation($query, $writer, $assertNamespace));
        }
        if ($this->pretending || !in_array($query->type, [QueryType::INSERT, QueryType::UPDATE, QueryType::DELETE], true)) {
            throw ConnectionException::invalidConfiguration('Pinned ledger mutation requires a real INSERT, UPDATE or DELETE.');
        }
        $this->assertSchemaReadWriter($writer);
        $frame = $this->managedTransactionToken();
        $finalSql = $this->prepareSqlForExecution($query->sql, $query->bindings, $query->origin);

        return $this->executeWithRetry($finalSql, $query->bindings, true, function (PDO $pdo) use ($query, $writer, $finalSql, $frame, $assertNamespace): int {
            $this->assertSchemaReadWriter($writer, $pdo);
            $this->assertSchemaFrame($frame);

            try {
                $assertNamespace?->__invoke();
                $statement = $this->runStatement($pdo, $finalSql, $query->bindings, true, $query->sql);

                try {
                    return $statement->rowCount();
                } finally {
                    $statement->closeCursor();
                }
            } catch (PDOException $failure) {
                throw $this->nonReplayableQueryFailure($finalSql, $query->bindings, $failure);
            }
        });
    }

    /**
     * Execute a schema reset statement once on an already selected writer.
     * Never replay native failure through a caller-provided retry policy.
     *
     * @internal
     * @param (\Closure():void)|null $assertNamespace
     * @throws Throwable
     */
    public function executePinnedSchemaStatement(string $sql, PDO $writer, ?\Closure $assertNamespace = null): void
    {
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            $this->runWithRunwireBinding($binding, fn() => $this->executePinnedSchemaStatement($sql, $writer, $assertNamespace));

            return;
        }
        if ($this->pretending || $this->pdo !== $writer) {
            throw ConnectionException::invalidConfiguration('Schema reset requires its original real writer.');
        }
        $frame = $this->managedTransactionToken();
        $finalSql = $this->prepareSqlForExecution($sql, [], SqlOrigin::RAW);
        $this->executeWithRetry($finalSql, [], true, function (PDO $pdo) use ($writer, $finalSql, $sql, $frame, $assertNamespace): PDOStatement {
            if ($pdo !== $writer || $this->pdo !== $writer) {
                throw ConnectionException::invalidConfiguration('Schema reset requires its original real writer.');
            }
            $this->assertSchemaFrame($frame);

            try {
                $assertNamespace?->__invoke();

                return $this->runStatement($pdo, $finalSql, [], true, $sql);
            } catch (PDOException $failure) {
                throw $this->nonReplayableQueryFailure($finalSql, [], $failure);
            }
        })->closeCursor();
    }

    /**
     * Resolve the selected MySQL-family namespace without dispatching observers.
     *
     * @internal
     * @throws SchemaException
     * @throws ConnectionException
     */
    public function mysqlSchemaNamespace(PDO $writer): string
    {
        $this->assertSchemaReadWriter($writer);
        $statement = $writer->query('SELECT DATABASE()');
        if ($statement === false) {
            throw SchemaException::invalid('Cannot read the selected database namespace.');
        }

        try {
            $database = $statement->fetchColumn();
        } finally {
            $statement->closeCursor();
        }
        if (!is_string($database)) {
            throw SchemaException::invalid('Native constraint removal requires a selected database.');
        }
        Blueprint::assertUnqualifiedIdentifier($database);

        return $database;
    }

    /**
     * Open a nonpersistent private schema session on the selected MariaDB writer.
     * Never publish it as the ordinary read or write handle.
     *
     * @internal
     * @throws Throwable
     */
    public function openMariaDBSchemaWriter(PDO $writer): PDO
    {
        $this->assertSchemaReadWriter($writer);
        if ($this->getDriverName() !== 'mariadb' || $this->pretending || $this->managedTransactionLevel() !== 0 || $this->effectiveWriterConfig === null) {
            throw ConnectionException::invalidConfiguration('Private MariaDB schema execution requires a real idle selected writer.');
        }

        return MariaDBSchemaWriter::open($this->driver, $this->effectiveWriterConfig, $writer);
    }

    /**
     * Read one authoritative catalog result from the writer, independent of
     * configured result fetch mode or read replicas. Not a write operation.
     *
     * @internal
     * @param array<int|string,mixed> $bindings
     * @param (\Closure():void)|null $assertNamespace
     * @return list<array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Throwable
     */
    public function selectSchemaRows(string $sql, array $bindings = [], ?PDO $writer = null, ?\Closure $assertNamespace = null): array
    {
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            return $this->runWithRunwireBinding($binding, fn(): array => $this->selectSchemaRows($sql, $bindings, $writer, $assertNamespace));
        }
        $this->assertExpectedQueryType($sql, QueryType::SELECT);
        if ($this->pretending) {
            throw ConnectionException::invalidConfiguration('Authoritative schema inspection requires real database execution.');
        }
        $this->assertSchemaReadWriter($writer);
        $frame = $writer === null ? null : $this->managedTransactionToken();
        $finalSql = $this->prepareSqlForExecution($sql, $bindings, SqlOrigin::RAW);

        $rows = $this->executeWithRetry(
            $finalSql,
            $bindings,
            false,
            function (PDO $pdo) use ($finalSql, $bindings, $sql, $writer, $frame, $assertNamespace): array {
                $this->assertSchemaReadWriter($writer, $pdo);
                if ($writer !== null) {
                    $this->assertSchemaFrame($frame);
                }

                try {
                    $assertNamespace?->__invoke();

                    return $this->fetchSchemaResult($pdo, $finalSql, $bindings, $sql);
                } catch (PDOException $failure) {
                    if ($writer === null) {
                        throw $failure;
                    }

                    throw $this->nonReplayableQueryFailure($finalSql, $bindings, $failure);
                }
            },
            forceWriter: true,
        );

        if ($writer !== null) {
            $this->assertSchemaReadWriter($writer);
            $this->assertSchemaFrame($frame);
        }

        return $rows;
    }

    /** @throws ConnectionException */
    private function assertSchemaFrame(?\stdClass $frame): void
    {
        if ($this->managedTransactionToken() !== $frame) {
            throw ConnectionException::invalidConfiguration('Pinned execution lost its managed transaction frame.');
        }
    }

    /** @throws ConnectionException */
    private function assertSchemaReadWriter(?PDO $writer, ?PDO $selected = null): void
    {
        if ($writer !== null && ($this->pdo !== $writer || ($selected !== null && $selected !== $writer))) {
            throw ConnectionException::invalidConfiguration('Pinned schema inspection requires its original real writer.');
        }
    }

    /**
     * @param array<int|string,mixed> $bindings
     * @return list<array<string,mixed>>
     * @throws Throwable
     */
    private function fetchSchemaResult(PDO $pdo, string $finalSql, array $bindings, string $sql): array
    {
        $statement = $this->runStatement($pdo, $finalSql, $bindings, true, $sql);

        try {
            /** @var list<array<string,mixed>> $rows */
            $rows = array_values($this->fetchAllRows($statement, PDO::FETCH_ASSOC));

            return $rows;
        } finally {
            $statement->closeCursor();
        }
    }
}
