<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection\Concerns;

use Infocyph\DBLayer\Connection\SqlStatementInspector;
use Infocyph\DBLayer\Driver\SQLServer\SQLServerDriver;
use Infocyph\DBLayer\Driver\Support\DriverProfile;
use Infocyph\DBLayer\Exceptions\QueryException;
use Infocyph\DBLayer\Monitoring\DatabaseMonitor;
use Infocyph\DBLayer\Query\Core\QueryType;
use PDO;
use WeakMap;

/**
 * Explicit on-demand database-system diagnostics and monitoring entry points.
 */
trait ConnectionMonitoring
{
    /** @var WeakMap<PDO,string>|null */
    private ?WeakMap $nativeServerVersions = null;

    /**
     * Inspect the execution plan for a SELECT statement.
     *
     * The returned rows retain the database-native plan representation.
     * PostgreSQL/MySQL return JSON plans by default; SQLite returns
     * EXPLAIN QUERY PLAN rows.
     *
     * @param array<int|string,mixed> $bindings
     * @return list<array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function explain(
        string $sql,
        array $bindings = [],
        bool $analyze = false,
        bool $buffers = false,
        bool $verbose = false,
    ): array {
        if (SqlStatementInspector::leadingStatementKeyword($sql) !== 'SELECT') {
            throw QueryException::invalidParameter(
                'sql',
                'Execution plans accept SELECT statements only.',
            );
        }

        if ($this->driver instanceof SQLServerDriver) {
            $preparedSql = $this->prepareSqlForExecution($sql, $bindings);

            if ($this->pretending) {
                $this->recordPretend($preparedSql, $bindings);

                return [];
            }

            return $this->driver->executeExplain(
                $this->getPdo(),
                $preparedSql,
                $bindings,
                $analyze,
                $buffers,
                $verbose,
            );
        }

        $serverVersion = null;

        if ($analyze && $this->driver->getName() === 'mysql' && !$this->pretending) {
            $serverVersion = $this->nativeServerVersion();
        }

        $explainSql = $this->driver->compileExplain(
            $sql,
            $analyze,
            $buffers,
            $verbose,
            $serverVersion,
        );

        return array_values($this->fetchAllFromKnownTypeStatement(
            $explainSql,
            $bindings,
            QueryType::SELECT,
        ));
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public function monitor(): DatabaseMonitor
    {
        return new DatabaseMonitor($this);
    }

    /**
     * Native projection support for an operation on the current write server.
     * This does not change legacy supportsReturning() or fallback behavior.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    public function supportsNativeReturning(QueryType $operation = QueryType::INSERT, bool $upsert = false): bool
    {
        if ($operation !== QueryType::INSERT || $this->pretending || $this->getDriverName() === 'mysql') {
            return false;
        }

        return DriverProfile::supportsNativeInsertReturning($this->getDriverName(), $this->nativeServerVersion(), $upsert);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    private function nativeServerVersion(): string
    {
        $pdo = $this->getPdo();
        $versions = $this->nativeServerVersions ??= new WeakMap();
        $version = $versions[$pdo] ?? null;
        if ($version !== null) {
            return $version;
        }

        $native = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);

        return $versions[$pdo] = is_string($native) || is_int($native) ? (string) $native : '';
    }
}
