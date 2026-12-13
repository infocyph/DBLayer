<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection\Concerns;

use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Query\Core\QueryType;
use Infocyph\DBLayer\Query\Core\SqlOrigin;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/** Authoritative catalog and pinned schema statement execution. */
trait ConnectionSchemaOperations
{
    /**
     * Execute a schema reset statement once on an already selected writer.
     * Never replay native failure through a caller-provided retry policy.
     *
     * @internal
     * @throws Throwable
     */
    public function executePinnedSchemaStatement(string $sql, PDO $writer): void
    {
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            $this->runWithRunwireBinding($binding, fn() => $this->executePinnedSchemaStatement($sql, $writer));

            return;
        }
        if ($this->pretending || $this->pdo !== $writer) {
            throw ConnectionException::invalidConfiguration('Schema reset requires its original real writer.');
        }
        $finalSql = $this->prepareSqlForExecution($sql, [], SqlOrigin::RAW);
        $this->executeWithRetry($finalSql, [], true, function (PDO $pdo) use ($writer, $finalSql, $sql): PDOStatement {
            if ($pdo !== $writer || $this->pdo !== $writer) {
                throw ConnectionException::invalidConfiguration('Schema reset requires its original real writer.');
            }

            try {
                return $this->runStatement($pdo, $finalSql, [], true, $sql);
            } catch (PDOException $failure) {
                $this->stats['errors']++;
                $this->recordPretend($finalSql, []);

                throw ConnectionException::queryFailed($finalSql, $failure->getMessage(), $failure);
            }
        })->closeCursor();
    }

    /**
     * Read one authoritative catalog result from the writer, independent of
     * configured result fetch mode or read replicas. Not a write operation.
     *
     * @internal
     * @param array<int|string,mixed> $bindings
     * @return list<array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Throwable
     */
    public function selectSchemaRows(string $sql, array $bindings = []): array
    {
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            return $this->runWithRunwireBinding($binding, fn(): array => $this->selectSchemaRows($sql, $bindings));
        }
        $this->assertExpectedQueryType($sql, QueryType::SELECT);
        if ($this->pretending) {
            throw ConnectionException::invalidConfiguration('Authoritative schema inspection requires real database execution.');
        }
        $finalSql = $this->prepareSqlForExecution($sql, $bindings, SqlOrigin::RAW);

        return $this->executeWithRetry(
            $finalSql,
            $bindings,
            false,
            function (PDO $pdo) use ($finalSql, $bindings, $sql): array {
                $statement = $this->runStatement($pdo, $finalSql, $bindings, true, $sql);

                try {
                    /** @var list<array<string,mixed>> $rows */
                    $rows = array_values($this->fetchAllRows($statement, PDO::FETCH_ASSOC));

                    return $rows;
                } finally {
                    $statement->closeCursor();
                }
            },
            forceWriter: true,
        );
    }
}
