<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection;

use Generator;
use Infocyph\DBLayer\Connection\Concerns\ConnectionCacheIdentity;
use Infocyph\DBLayer\Connection\Concerns\ConnectionInternals;
use Infocyph\DBLayer\Connection\Concerns\ConnectionMonitoring;
use Infocyph\DBLayer\Connection\Concerns\ConnectionResultNormalization;
use Infocyph\DBLayer\Connection\Concerns\ConnectionRunwire;
use Infocyph\DBLayer\Connection\Concerns\ConnectionStreaming;
use Infocyph\DBLayer\Driver\Contracts\DriverInterface;
use Infocyph\DBLayer\Driver\Contracts\QueryCompilerInterface;
use Infocyph\DBLayer\Driver\Support\Capabilities;
use Infocyph\DBLayer\Driver\Support\DriverRegistry;
use Infocyph\DBLayer\Driver\Support\TablePrefixMapper;
use Infocyph\DBLayer\Events\DatabaseEvents\QueryExecuted;
use Infocyph\DBLayer\Events\DatabaseEvents\QueryExecuting;
use Infocyph\DBLayer\Events\DatabaseEvents\QueryFailed;
use Infocyph\DBLayer\Events\Events;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Exceptions\QueryException;
use Infocyph\DBLayer\Exceptions\SecurityException;
use Infocyph\DBLayer\Query\Core\CompiledQuery;
use Infocyph\DBLayer\Query\Core\DriverResult;
use Infocyph\DBLayer\Query\Core\QueryType;
use Infocyph\DBLayer\Query\Core\SqlOrigin;
use Infocyph\DBLayer\Query\Executor;
use Infocyph\DBLayer\Query\Expression;
use Infocyph\DBLayer\Query\QueryBuilder;
use Infocyph\DBLayer\Security\Security;
use Infocyph\DBLayer\Transaction\TransactionManager;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * Database Connection Manager
 *
 * Manages PDO connections with support for:
 * - Multiple database drivers (MySQL, PostgreSQL, SQLite, custom)
 * - Read/write splitting
 * - Automatic reconnection on connection loss
 * - Lightweight health checks
 * - Query statistics & performance sampling
 * - Driver + compiler pipeline for structured queries
 * - Optional SQL security validation (config-driven)
 */
final class Connection
{
    use ConnectionCacheIdentity;
    use ConnectionInternals;
    use ConnectionMonitoring;
    use ConnectionResultNormalization;
    use ConnectionRunwire;
    use ConnectionStreaming;

    /**
     * Hard upper bound for retry-policy guided query retries.
     */
    private const int MAX_QUERY_RETRY_ATTEMPTS = 5;

    /**
     * Maximum reconnection attempts for a single failing operation.
     */
    private const int MAX_RECONNECT_ATTEMPTS = 3;

    /**
     * Shared in-memory PDO used to build empty statement handles in pretend mode.
     */
    private static ?PDO $pretendPdo = null;

    /**
     * Query compiler for this connection.
     */
    private readonly QueryCompilerInterface $compiler;

    /**
     * Driver for this connection.
     */
    private readonly DriverInterface $driver;

    /**
     * Stateful read-replica strategy coordinator.
     */
    private readonly ReplicaSelector $replicaSelector;

    /**
     * Query executor for this connection.
     */
    private ?Executor $executor = null;

    /**
     * Default fetch mode for reads and streaming.
     */
    private int $fetchMode = PDO::FETCH_ASSOC;

    /**
     * Optional health monitor for this connection.
     */
    private ?HealthCheck $healthCheck = null;

    /**
     * Lifecycle hooks around connect/reconnect/failure events.
     *
     * @var array{
     *   beforeConnect:list<callable(self,bool):void>,
     *   afterConnect:list<callable(self,bool):void>,
     *   beforeReconnect:list<callable(self,bool,int):void>,
     *   afterReconnect:list<callable(self,bool,int):void>,
     *   onConnectionFailure:list<callable(self,bool,int,Throwable):void>
     * }
     */
    private array $lifecycleHooks = [
        'beforeConnect' => [],
        'afterConnect' => [],
        'beforeReconnect' => [],
        'afterReconnect' => [],
        'onConnectionFailure' => [],
    ];

    /**
     * Write PDO connection.
     */
    private ?PDO $pdo = null;

    /**
     * Whether connection is in non-executing "pretend" mode.
     */
    private bool $pretending = false;

    /**
     * Whether any cooperative query cancellation/deadline/timeout budget is active.
     */
    private bool $queryBudgetActive = false;

    /**
     * Optional cancellation checker called before query attempts.
     *
     * @var null|callable():bool
     */
    private $queryCancellationChecker;

    /**
     * SQL query comment context.
     *
     * @var array<string,mixed>
     */
    private array $queryCommentContext;

    /**
     * Optional absolute query deadline (microtime(true) timestamp).
     */
    private ?float $queryDeadlineAt = null;

    /**
     * Whether connection-level query lifecycle events are emitted.
     */
    private bool $queryEventsEnabled = true;

    /**
     * Optional query recorder for "pretend" mode.
     *
     * @var null|callable(string,array<int|string,mixed>):void
     */
    private $queryRecorder;

    /**
     * Optional retry policy callback for connection errors.
     *
     * @var null|callable(\Throwable,int,string,array<int|string,mixed>):mixed
     */
    private $queryRetryPolicy;

    /**
     * Optional per-query timeout budget in milliseconds.
     */
    private ?int $queryTimeoutMs = null;

    /**
     * Read replica PDO connection.
     */
    private ?PDO $readPdo = null;

    /**
     * Indicates whether a write has occurred on this connection instance.
     *
     * Used by sticky read-after-write behavior.
     */
    private bool $recordsModified = false;

    /**
     * Whether to run SQL security checks (heuristics, length, bindings).
     */
    private bool $securityChecks;

    /**
     * Prepared statement cache buckets in least-to-most-recently-used order.
     *
     * @var array{write:array<string,PDOStatement>,read:array<string,PDOStatement>}
     */
    private array $statementCache = [
        'write' => [],
        'read' => [],
    ];

    /**
     * Active PDO object ids for statement cache buckets.
     *
     * @var array{write:int|null,read:int|null}
     */
    private array $statementCachePdoIds = [
        'write' => null,
        'read' => null,
    ];

    /**
     * Query statistics.
     *
     * @var array{queries:int,writes:int,reads:int,errors:int}
     */
    private array $stats = [
        'queries' => 0,
        'writes' => 0,
        'reads' => 0,
        'errors' => 0,
    ];

    /**
     * Table prefix used by the grammar.
     */
    private string $tablePrefix;

    /**
     * Transaction manager for this connection.
     */
    private ?TransactionManager $transactionManager = null;

    /**
     * Create a new connection instance.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public function __construct(
        /**
         * Connection configuration.
         */
        private ConnectionConfig $config,
        /**
         * Logical connection name used for diagnostics and cache identity.
         */
        private readonly string $name = 'default',
    ) {
        $this->tablePrefix = TablePrefixMapper::validatedPrefix($this->config->get('prefix', ''));
        $this->securityChecks = $this->config->isSecurityEnabled();
        $this->queryCommentContext = $this->config->getQueryCommentContext();

        $this->driver = DriverRegistry::resolve($this->config->getDriver());
        $this->compiler = $this->driver->createCompiler();
        $this->compiler->setTablePrefix($this->tablePrefix);
        $this->replicaSelector = new ReplicaSelector($this->config);
    }

    /**
     * Register a callback that runs after the surrounding top-level commit.
     *
     * @param callable():void $callback
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public function afterCommit(callable $callback): void
    {
        if ($this->managedTransactionLevel() === 0 && $this->hasActiveNativeTransaction()) {
            throw ConnectionException::transactionError(
                'afterCommit callbacks require DBLayer-managed transaction ownership.',
            );
        }

        $this->getTransactionManager()->afterCommit($this, $callback);
    }

    /**
     * Register hook executed right after connecting write/read PDO.
     *
     * Hook signature: fn(Connection $connection, bool $isWrite): void
     * @param callable(self,bool):void $hook
     */
    public function afterConnect(callable $hook): self
    {
        $this->lifecycleHooks['afterConnect'][] = $hook;

        return $this;
    }

    /**
     * Register hook executed after a successful reconnect.
     *
     * Hook signature: fn(Connection $connection, bool $isWrite, int $attempt): void
     * @param callable(self,bool,int):void $hook
     */
    public function afterReconnect(callable $hook): self
    {
        $this->lifecycleHooks['afterReconnect'][] = $hook;

        return $this;
    }

    /**
     * Attach an explicit HealthCheck monitor to this connection.
     */
    public function attachHealthCheck(HealthCheck $healthCheck): void
    {
        $this->healthCheck = $healthCheck;
    }

    /**
     * Register hook executed right before connecting write/read PDO.
     *
     * Hook signature: fn(Connection $connection, bool $isWrite): void
     * @param callable(self,bool):void $hook
     */
    public function beforeConnect(callable $hook): self
    {
        $this->lifecycleHooks['beforeConnect'][] = $hook;

        return $this;
    }

    /**
     * Register hook executed before each reconnect attempt.
     *
     * Hook signature: fn(Connection $connection, bool $isWrite, int $attempt): void
     * @param callable(self,bool,int):void $hook
     */
    public function beforeReconnect(callable $hook): self
    {
        $this->lifecycleHooks['beforeReconnect'][] = $hook;

        return $this;
    }

    /**
     * Begin a managed transaction (supports nesting/savepoints).
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function begin(): void
    {
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            $this->runWithRunwireBinding($binding, fn() => $this->begin());

            return;
        }

        $this->getTransactionManager()->begin($this);
    }

    /**
     * Begin the native PDO transaction used by the managed transaction engine.
     *
     * @internal
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    public function beginNativeTransaction(): bool
    {
        return $this->getPdo()->beginTransaction();
    }

    /**
     * Begin a managed transaction using the familiar PDO-style name.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function beginTransaction(): bool
    {
        $this->begin();

        return true;
    }

    /**
     * Alias for getCapabilities() to improve readability in higher-level code.
     */
    public function capabilities(): Capabilities
    {
        return $this->getCapabilities();
    }

    /**
     * Reset SQL query comment context map.
     */
    public function clearQueryCommentContext(): self
    {
        $this->queryCommentContext = [];

        return $this;
    }

    /**
     * Commit the current managed transaction.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     */
    public function commit(): bool
    {
        $this->commitTransaction();

        return true;
    }

    /**
     * Commit the native PDO transaction used by the managed transaction engine.
     *
     * @internal
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    public function commitNativeTransaction(): bool
    {
        return $this->getPdo()->commit();
    }

    /**
     * Commit transaction using the transaction manager.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     */
    public function commitTransaction(): void
    {
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            $this->runWithRunwireBinding($binding, fn() => $this->commitTransaction());

            return;
        }

        $this->getTransactionManager()->commit($this);
    }

    /**
     * Run a delete statement.
     *
     * @param array<int|string,mixed> $bindings
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function delete(string $sql, array $bindings = []): int
    {
        $this->assertExpectedQueryType($sql, QueryType::DELETE);

        return $this->executeKnownType($sql, $bindings, QueryType::DELETE)->rowCount();
    }

    /**
     * Disable SQL security checks for this connection instance.
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     */
    public function disableSecurityChecks(): void
    {
        if (!Security::isInsecureModeAllowed()) {
            throw SecurityException::unsafeOperation(
                'Disabling connection-level SQL security checks is blocked outside local/testing environments.',
            );
        }

        $this->securityChecks = false;
    }

    public function effectiveMaxBindParameters(): int
    {
        $configured = $this->config->securityConfig()['max_params'] ?? 512;

        return min($this->driver->maxBindParameters(), is_int($configured) ? $configured : 512);
    }

    /**
     * Enable SQL security checks for this connection instance.
     */
    public function enableSecurityChecks(): void
    {
        $this->securityChecks = true;
    }

    /**
     * Execute a statement with automatic reconnection on connection loss.
     *
     * @param array<int|string,mixed> $bindings
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function execute(string $sql, array $bindings = []): PDOStatement
    {
        $isWrite = $this->isWriteQuery($sql);

        return $this->executeTypedStatement($sql, $bindings, $isWrite);
    }

    /**
     * Get declared capabilities for this driver.
     */
    public function getCapabilities(): Capabilities
    {
        return $this->driver->getCapabilities();
    }

    /**
     * Get the query compiler for this connection.
     */
    public function getCompiler(): QueryCompilerInterface
    {
        return $this->compiler;
    }

    /**
     * Get the connection configuration.
     */
    public function getConfig(): ConnectionConfig
    {
        return $this->config;
    }

    /**
     * Get database name.
     */
    public function getDatabaseName(): string
    {
        return $this->config->getDatabase();
    }

    /**
     * Get the resolved driver instance.
     */
    public function getDriver(): DriverInterface
    {
        return $this->driver;
    }

    /**
     * Get driver name.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public function getDriverName(): string
    {
        return $this->config->getDriver();
    }

    /**
     * Expose the configured query executor instance.
     */
    public function getExecutorInstance(): Executor
    {
        return $this->getExecutor();
    }

    /**
     * Get active fetch mode for reads/streaming.
     */
    public function getFetchMode(): int
    {
        return $this->fetchMode;
    }

    /**
     * Lazily create / get the HealthCheck monitor for this connection.
     */
    public function getHealthCheck(): HealthCheck
    {
        $this->healthCheck ??= new HealthCheck($this);

        return $this->healthCheck;
    }

    /**
     * Get the logical connection name.
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Get the write PDO connection.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    public function getPdo(): PDO
    {
        if ($this->pdo === null) {
            $this->connect();
        }

        if ($this->pdo === null) {
            throw ConnectionException::connectionFailed(
                $this->config->getDriver(),
                'Write PDO was not initialized.',
            );
        }

        return $this->pdo;
    }

    /**
     * Get active SQL query comment context.
     *
     * @return array<string,string>
     */
    public function getQueryCommentContext(): array
    {
        return $this->normalizeCommentContext($this->queryCommentContext);
    }

    /**
     * Get active per-query timeout budget in milliseconds.
     */
    public function getQueryTimeoutMs(): ?int
    {
        return $this->queryTimeoutMs;
    }

    /**
     * Get read-replica selection telemetry for this connection.
     *
     * @return array{
     *   strategy:string,
     *   selected_index:int|null,
     *   latencies_ms:array<int,float>
     * }
     */
    public function getReadReplicaInfo(): array
    {
        return $this->replicaSelector->info();
    }

    /**
     * Get connection statistics.
     *
     * @return array{queries:int,writes:int,reads:int,errors:int}
     */
    public function getStats(): array
    {
        return $this->stats;
    }

    /**
     * Get the table prefix.
     */
    public function getTablePrefix(): string
    {
        return $this->tablePrefix;
    }

    /**
     * Whether the already-open write handle is inside a PDO-owned transaction.
     *
     * This check never opens a new PDO connection.
     */
    public function hasActiveNativeTransaction(): bool
    {
        return $this->pdo?->inTransaction() ?? false;
    }

    /**
     * Whether this connection has an attached HealthCheck.
     */
    public function hasHealthCheck(): bool
    {
        return $this->healthCheck !== null;
    }

    /**
     * Whether sticky read-after-write routing is currently active.
     */
    public function hasStickyWrite(): bool
    {
        return $this->config->isSticky() && $this->recordsModified;
    }

    /**
     * Run an insert statement.
     *
     * @param array<int|string,mixed> $bindings
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function insert(string $sql, array $bindings = []): bool
    {
        $this->assertExpectedQueryType($sql, QueryType::INSERT);

        return $this->executeKnownType($sql, $bindings, QueryType::INSERT)->rowCount() > 0;
    }

    /**
     * Check if in transaction.
     */
    public function inTransaction(): bool
    {
        return $this->managedTransactionLevel() > 0 || ($this->pdo?->inTransaction() ?? false);
    }

    /**
     * Invalidate query-cache tags after a managed commit, or immediately when
     * an externally owned native transaction makes deferred commit ownership unknowable.
     *
     * @param list<string> $tags
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \LogicException
     */
    public function invalidateQueryCacheTagsAfterCommit(array $tags): void
    {
        if ($tags === [] || !$this->hasQueryCache()) {
            return;
        }

        $cache = $this->queryCache();
        if ($this->managedTransactionLevel() === 0 && $this->hasActiveNativeTransaction()) {
            throw ConnectionException::invalidConfiguration(
                'Cache invalidation cannot be deferred for an externally owned native PDO transaction.',
            );
        }

        $this->afterCommit(static function () use ($cache, $tags): void {
            $cache->invalidateTags($tags);
        });
    }

    /**
     * Whether the write PDO has already been opened.
     */
    public function isConnected(): bool
    {
        return $this->pdo !== null;
    }

    /**
     * Check if connection is healthy.
     *
     * If a HealthCheck is attached, delegates to it; otherwise falls back to a
     * lightweight "SELECT 1" ping.
     */
    public function isHealthy(): bool
    {
        if ($this->healthCheck !== null) {
            return $this->healthCheck->isHealthy();
        }

        if ($this->pdo === null) {
            return false;
        }

        try {
            $this->pdo->query('SELECT 1');

            return true;
        } catch (PDOException) {
            return false;
        }
    }

    /**
     * Get the last inserted ID.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    public function lastInsertId(?string $name = null): string
    {
        $id = $this->getPdo()->lastInsertId($name);

        return $id === false ? '' : $id;
    }

    /**
     * Return managed transaction nesting without opening PDO.
     */
    public function managedTransactionLevel(): int
    {
        return $this->transactionManager?->level($this) ?? 0;
    }

    /**
     * Merge SQL query comment context map.
     *
     * @param array<string,mixed> $context
     */
    public function mergeQueryCommentContext(array $context): self
    {
        $this->queryCommentContext = array_replace(
            $this->queryCommentContext,
            $this->normalizeCommentContext($context),
        );

        return $this;
    }

    /**
     * Register hook executed when connect/reconnect attempt fails.
     *
     * Hook signature: fn(Connection $connection, bool $isWrite, int $attempt, Throwable $error): void
     * @param callable(self,bool,int,Throwable):void $hook
     */
    public function onConnectionFailure(callable $hook): self
    {
        $this->lifecycleHooks['onConnectionFailure'][] = $hook;

        return $this;
    }

    /**
     * "Pretend" to execute queries and return the list of queries that would run.
     *
     * The callback runs in non-executing mode; queries are recorded but not sent
     * to the configured database connection.
     *
     * @param callable(self):void $callback
     * @return array<int,array{sql:string,bindings:array<int|string,mixed>}>
     */
    public function pretend(callable $callback): array
    {
        $logged = [];
        $previousRecorder = $this->queryRecorder;
        $previousPretending = $this->pretending;

        $this->queryRecorder = static function (string $sql, array $bindings) use (&$logged): void {
            $logged[] = [
                'sql' => $sql,
                'bindings' => $bindings,
            ];
        };
        $this->pretending = true;

        try {
            $callback($this);
        } finally {
            $this->pretending = $previousPretending;
            $this->queryRecorder = $previousRecorder;
        }

        return $logged;
    }

    /**
     * Create a fresh query builder bound to this connection.
     */
    public function query(): QueryBuilder
    {
        return new QueryBuilder($this, $this->getExecutor());
    }

    /**
     * Create a raw SQL expression.
     */
    public function raw(string $value): Expression
    {
        return new Expression($value);
    }

    /**
     * Execute a callback inside a read-only transaction when supported.
     *
     * @param callable(self):mixed $callback
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function readOnlyTransaction(callable $callback, int $attempts = 1): mixed
    {
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            return $this->runWithRunwireBinding($binding, fn(): mixed => $this->readOnlyTransaction($callback, $attempts));
        }

        return $this->transaction(
            function (self $connection) use ($callback): mixed {
                $connection->applyReadOnlyTransactionMode();

                return $callback($connection);
            },
            $attempts,
        );
    }

    /**
     * Reconnect to database with exponential backoff (write or read).
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function reconnect(bool $isWrite): void
    {
        $attempt = 0;

        while ($attempt < self::MAX_RECONNECT_ATTEMPTS) {
            $attempt++;
            $this->dispatchBeforeReconnect($isWrite, $attempt);

            try {
                if ($isWrite) {
                    $this->pdo = null;
                    $this->clearStatementCacheBucket(true);
                    $this->connect();
                } else {
                    $this->readPdo = null;
                    $this->clearStatementCacheBucket(false);
                    $this->connectRead();
                }
                $this->dispatchAfterReconnect($isWrite, $attempt);

                return;
            } catch (ConnectionException $e) {
                $this->dispatchConnectionFailure($isWrite, $attempt, $e);

                if ($attempt >= self::MAX_RECONNECT_ATTEMPTS) {
                    throw ConnectionException::maxReconnectAttemptsReached(self::MAX_RECONNECT_ATTEMPTS);
                }

                $this->cooperativeSleep(0.1 * (float) $attempt);
            }
        }
    }

    /**
     * Sanitize request-local state before a pool reuses this wrapper.
     */
    public function resetRuntimeStateForReuse(): bool
    {
        $this->runtimeReuseGeneration++;

        try {
            $unsafe = $this->managedTransactionLevel() > 0
                || ($this->pdo?->inTransaction() ?? false)
                || $this->activeStreamIterators > 0
                || $this->activeStatementCursors !== [];
        } catch (PDOException) {
            // Unknown native state must never return to the idle pool.
            $unsafe = true;
        }

        if ($unsafe) {
            $this->closeActiveStatementCursors();

            return false;
        }

        $this->transactionManager?->clear();
        $this->resetRequestRuntimeState();

        return $this->sanitizeRuntimeStateForReuse();
    }

    /**
     * Reset statistics.
     */
    public function resetStats(): void
    {
        $this->stats = [
            'queries' => 0,
            'writes' => 0,
            'reads' => 0,
            'errors' => 0,
        ];
    }

    /**
     * Roll back the current managed transaction.
     */
    public function rollBack(): bool
    {
        $this->rollbackTransaction();

        return true;
    }

    /**
     * Roll back the native PDO transaction used by the managed transaction engine.
     *
     * @internal
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    public function rollBackNativeTransaction(): bool
    {
        return $this->getPdo()->rollBack();
    }

    /**
     * Roll back transaction using the transaction manager.
     */
    public function rollbackTransaction(): void
    {
        $this->getTransactionManager()->rollback($this);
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

        if ($type === QueryType::SELECT) {
            $rows = $this->fetchAllFromKnownTypeStatement(
                $query->sql,
                $query->bindings,
                QueryType::SELECT,
                $query->origin,
            );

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
                $returned = $this->fetchAllRows($statement, $this->fetchMode);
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
     * @return positive-int
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    public function safeBatchSize(int $parametersPerRow = 1, int $fixedBindings = 0, ?int $requested = null): int
    {
        if ($parametersPerRow < 1 || $fixedBindings < 0) {
            throw QueryException::invalidParameter('batch', 'Batch parameter counts must be positive/non-negative.');
        }

        $available = $this->effectiveMaxBindParameters() - $fixedBindings;
        if ($available < $parametersPerRow) {
            throw QueryException::invalidParameter('batch', 'Fixed bindings leave no room for one batch row.');
        }

        $rows = intdiv($available, $parametersPerRow);

        return max(1, $requested === null ? $rows : min($rows, max(1, $requested)));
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

        if ($this->getDriverName() === 'mssql' || !in_array($this->fetchMode, [PDO::FETCH_ASSOC, PDO::FETCH_NUM, PDO::FETCH_BOTH], true)) {
            $row = $this->select($sql, $bindings)[0] ?? null;
        } else {
            $this->assertExpectedQueryType($sql, QueryType::SELECT);
            $statement = $this->executeKnownType($sql, $bindings, QueryType::SELECT);
            try {
                $row = $statement->fetch($this->fetchMode);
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
     * Run a select statement.
     *
     * @param array<int|string,mixed> $bindings
     * @return array<int,array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function select(string $sql, array $bindings = []): array
    {
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            return $this->runWithRunwireBinding($binding, fn(): array => $this->select($sql, $bindings));
        }

        $this->assertExpectedQueryType($sql, QueryType::SELECT);
        $statement = $this->executeKnownType($sql, $bindings, QueryType::SELECT);

        /** @var array<int,array<string,mixed>> $rows */
        $rows = $this->fetchAllRows($statement, $this->fetchMode);

        return $rows;
    }

    /**
     * Run a query that may return multiple result sets.
     *
     * @param array<int|string,mixed> $bindings
     * @return list<list<array<string,mixed>>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function selectResultSets(string $sql, array $bindings = []): array
    {
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            return $this->runWithRunwireBinding($binding, fn(): array => $this->selectResultSets($sql, $bindings));
        }

        $statement = $this->execute($sql, $bindings);
        $results = [];
        $fetchMode = $this->fetchMode;

        while (true) {
            if ($statement->columnCount() > 0) {
                /** @var list<array<string,mixed>> $rows */
                $rows = $this->fetchAllRows($statement, $fetchMode);
                $results[] = $rows;
            }

            try {
                $hasMore = $statement->nextRowset();
            } catch (PDOException) {
                $hasMore = false;
            }

            if (!$hasMore) {
                break;
            }
        }

        return $results;
    }

    /**
     * Set database name (returns self for chaining).
     * @throws \InvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public function setDatabaseName(string $database): self
    {
        $this->config = $this->config->with('database', $database);
        $this->resetCacheIdentityFingerprints();
        $this->disconnect();

        return $this;
    }

    /**
     * Set default fetch mode used by read helpers and streaming.
     */
    public function setFetchMode(int $fetchMode): self
    {
        $this->fetchMode = $fetchMode;

        return $this;
    }

    /**
     * Replace SQL query comment context map.
     *
     * @param array<string,mixed> $context
     */
    public function setQueryCommentContext(array $context): self
    {
        $this->queryCommentContext = $this->normalizeCommentContext($context);

        return $this;
    }

    /**
     * Set absolute query deadline timestamp (microtime(true) format).
     */
    public function setQueryDeadlineAt(?float $deadlineAt): self
    {
        $this->queryDeadlineAt = $deadlineAt;
        $this->refreshQueryBudgetActive();

        return $this;
    }

    /**
     * Set per-query timeout budget in milliseconds.
     */
    public function setQueryTimeoutMs(?int $timeoutMs): self
    {
        $next = $timeoutMs !== null && $timeoutMs > 0 ? $timeoutMs : null;

        if ($this->queryTimeoutMs === $next) {
            return $this;
        }

        $this->queryTimeoutMs = $next;
        $this->refreshQueryBudgetActive();
        $this->syncServerSideStatementTimeouts();

        return $this;
    }

    /**
     * Set the table prefix used by the active compiler.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public function setTablePrefix(string $prefix): self
    {
        $prefix = TablePrefixMapper::validatedPrefix($prefix);
        $this->compiler->setTablePrefix($prefix);
        $this->tablePrefix = $prefix;
        $this->resetCacheIdentityFingerprints();

        return $this;
    }

    /**
     * Execute a general statement (INSERT, UPDATE, DELETE, DDL).
     *
     * @param array<int|string,mixed> $bindings
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function statement(string $sql, array $bindings = []): bool
    {
        $this->execute($sql, $bindings);

        return true;
    }

    public function supportsInsertIgnore(): bool
    {
        return $this->driver->getCapabilities()->supportsInsertIgnore;
    }

    public function supportsJson(): bool
    {
        return $this->driver->getCapabilities()->supportsJson;
    }

    /**
     * Capability helpers – useful for QueryBuilder / grammar decisions.
     */
    public function supportsReturning(): bool
    {
        return $this->driver->getCapabilities()->supportsReturning;
    }

    public function supportsSavepoints(): bool
    {
        return $this->driver->getCapabilities()->supportsSavepoints;
    }

    public function supportsSchemas(): bool
    {
        return $this->driver->getCapabilities()->supportsSchemas;
    }

    public function supportsUpsert(): bool
    {
        return $this->driver->getCapabilities()->supportsUpsert;
    }

    public function supportsWindowFunctions(): bool
    {
        return $this->driver->getCapabilities()->supportsWindowFunctions;
    }

    /**
     * Get a query builder for the given table.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    public function table(string $table): QueryBuilder
    {
        return $this->query()->from($table);
    }

    /**
     * Execute a callback within a transaction using the Transaction wrapper.
     *
     * @param callable(self):mixed $callback
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function transaction(callable $callback, int $attempts = 1): mixed
    {
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            return $this->runWithRunwireBinding($binding, fn(): mixed => $this->transaction($callback, $attempts));
        }

        return $this->getTransactionManager()->execute($this, $callback, $attempts);
    }

    /**
     * Get the transaction nesting level (via Transaction wrapper).
     */
    public function transactionLevel(): int
    {
        return $this->managedTransactionLevel();
    }

    /**
     * Get transaction statistics for this connection.
     *
     * @return array{
     *   total:int,
     *   committed:int,
     *   rolled_back:int,
     *   deadlocks:int,
     *   in_transaction:bool,
     *   current_level:int,
     *   savepoints:int,
     *   elapsed_time:float
     * }|array{}
     */
    public function transactionStats(): array
    {
        return $this->transactionManager?->getStats($this) ?? [];
    }

    /**
     * Execute an unprepared statement.
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Throwable
     */
    public function unprepared(string $sql): bool
    {
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            return $this->runWithRunwireBinding($binding, fn(): bool => $this->unprepared($sql));
        }

        $securityConfig = $this->config->securityConfig();

        if ($this->securityChecks) {
            Security::validateQuery($sql, [], $securityConfig);
        }

        $this->enforceRateLimitIfConfigured($securityConfig);
        $finalSql = $this->applyQueryComment($sql);

        $isWrite = $this->isWriteQuery($sql);

        return $this->executeWithRetry(
            $finalSql,
            [],
            $isWrite,
            static function (PDO $pdo) use ($finalSql): bool {
                $pdo->exec($finalSql);

                return true;
            },
            static fn(): bool => true,
        );
    }

    /**
     * Run an update statement.
     *
     * @param array<int|string,mixed> $bindings
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function update(string $sql, array $bindings = []): int
    {
        $this->assertExpectedQueryType($sql, QueryType::UPDATE);

        return $this->executeKnownType($sql, $bindings, QueryType::UPDATE)->rowCount();
    }

    /**
     * Execute callback while suppressing connection-level query events.
     *
     * @template TResult
     * @param callable():TResult $callback
     * @return TResult
     */
    public function withoutQueryEvents(callable $callback): mixed
    {
        $previous = $this->queryEventsEnabled;
        $this->queryEventsEnabled = false;

        try {
            return $callback();
        } finally {
            $this->queryEventsEnabled = $previous;
        }
    }

    /**
     * Execute callback with temporary cancellation checker.
     */
    public function withQueryCancellation(callable $checker, callable $callback): mixed
    {
        $previous = $this->queryCancellationChecker;
        $this->queryCancellationChecker = $previous === null
            ? $checker
            : static fn(): bool => $previous() || $checker();
        $this->refreshQueryBudgetActive();

        try {
            return $callback();
        } finally {
            $this->queryCancellationChecker = $previous;
            $this->refreshQueryBudgetActive();
        }
    }

    /**
     * Execute callback with an absolute deadline relative to now.
     */
    public function withQueryDeadline(float $seconds, callable $callback): mixed
    {
        $previous = $this->queryDeadlineAt;
        $deadlineAt = microtime(true) + max(0.0, $seconds);
        $this->queryDeadlineAt = $previous === null ? $deadlineAt : min($previous, $deadlineAt);
        $this->refreshQueryBudgetActive();

        try {
            return $callback();
        } finally {
            $this->queryDeadlineAt = $previous;
            $this->refreshQueryBudgetActive();
        }
    }

    /**
     * Execute callback with temporary retry policy.
     *
     * Retry policy signature:
     *  fn(Throwable $error, int $attempt, string $sql, array $bindings): bool
     */
    public function withQueryRetryPolicy(callable $policy, callable $callback): mixed
    {
        $previous = $this->queryRetryPolicy;
        $this->queryRetryPolicy = $policy;

        try {
            return $callback();
        } finally {
            $this->queryRetryPolicy = $previous;
        }
    }

    /**
     * Execute callback with temporary query timeout.
     */
    public function withQueryTimeoutMs(?int $timeoutMs, callable $callback): mixed
    {
        $previous = $this->queryTimeoutMs;
        $this->setQueryTimeoutMs($timeoutMs);

        try {
            return $callback();
        } finally {
            $this->setQueryTimeoutMs($previous);
        }
    }

    /**
     * Generator alias for stream().
     *
     * @param array<int|string,mixed> $bindings
     * @return Generator<mixed>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function yieldRows(string $sql, array $bindings = [], ?int $fetchMode = null): Generator
    {
        yield from $this->stream($sql, $bindings, $fetchMode);
    }

    /**
     * Shared PDO used only to fabricate PDOStatement instances in pretend mode.
     */
    private static function pretendPdo(): PDO
    {
        self::$pretendPdo ??= new PDO('sqlite::memory:', '', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        return self::$pretendPdo;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    private function assertExpectedQueryType(string $sql, QueryType $expected): void
    {
        $actual = SqlStatementInspector::leadingStatementKeyword($sql);
        $expectedKeyword = strtoupper($expected->value);

        if ($actual !== $expectedKeyword) {
            throw QueryException::invalidParameter(
                'sql',
                sprintf('%s() requires a %s statement; received %s.', $expected->value, $expectedKeyword, $actual ?: 'UNKNOWN'),
            );
        }
    }

    /**
     * @param array<int|string,mixed> $bindings
     */
    private function dispatchQueryExecutedEvent(
        string $sql,
        array $bindings,
        float $durationMs,
        ?int $rowsAffected,
    ): void {
        if (!$this->queryEventsEnabled) {
            return;
        }

        Events::dispatch(
            'db.query.executed',
            [new QueryExecuted($sql, $bindings, $durationMs, $this, $rowsAffected)],
        );
    }

    /**
     * @param array<int|string,mixed> $bindings
     */
    private function dispatchQueryExecutingEvent(string $sql, array $bindings): void
    {
        if (!$this->queryEventsEnabled) {
            return;
        }

        Events::dispatch(
            'db.query.executing',
            [new QueryExecuting($sql, $bindings, $this)],
        );
    }

    /**
     * @param array<int|string,mixed> $bindings
     */
    private function dispatchQueryFailedEvent(
        string $sql,
        array $bindings,
        float $durationMs,
        Throwable $exception,
        int $attempts,
    ): void {
        if (!$this->queryEventsEnabled) {
            return;
        }

        Events::dispatch(
            'db.query.failed',
            [new QueryFailed($sql, $bindings, $durationMs, $this, $exception, $attempts)],
        );
    }

    /**
     * Execute a query with explicit type, bypassing SQL write/read classification.
     *
     * @param array<int|string,mixed> $bindings
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function executeKnownType(
        string $sql,
        array $bindings,
        QueryType $type,
        SqlOrigin $origin = SqlOrigin::RAW,
    ): PDOStatement {
        return $this->executeTypedStatement($sql, $bindings, $type !== QueryType::SELECT, $origin);
    }

    /**
     * Execute statement using known read/write intent.
     *
     * @param array<int|string,mixed> $bindings
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function executeTypedStatement(
        string $sql,
        array $bindings,
        bool $isWrite,
        SqlOrigin $origin = SqlOrigin::RAW,
    ): PDOStatement {
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            return $this->runWithRunwireBinding($binding, fn(): PDOStatement => $this->executeTypedStatement($sql, $bindings, $isWrite, $origin));
        }

        $finalSql = $this->prepareSqlForExecution($sql, $bindings, $origin);

        return $this->executeWithRetry(
            $finalSql,
            $bindings,
            $isWrite,
            fn(PDO $pdo): PDOStatement => $this->runStatement($pdo, $finalSql, $bindings, $isWrite, $sql),
            fn(): PDOStatement => $this->createPretendStatement($isWrite),
        );
    }

    /**
     * Run a statement lifecycle with retry/pretend/security-budget handling.
     *
     * @template TResult
     * @param array<int|string,mixed> $bindings
     * @param callable(PDO):TResult $operation
     * @param callable():TResult $pretendResult
     * @return TResult
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Throwable
     */
    private function executeWithRetry(
        string $sql,
        array $bindings,
        bool $isWrite,
        callable $operation,
        callable $pretendResult,
    ): mixed {
        if ($this->pretending) {
            $this->assertNotCancelled();
            $this->recordPretend($sql, $bindings);

            return $pretendResult();
        }

        if (
            $isWrite
            && $this->hasQueryCache()
            && $this->managedTransactionLevel() === 0
            && $this->hasActiveNativeTransaction()
        ) {
            throw ConnectionException::invalidConfiguration(
                'Cache-aware DBLayer writes are not supported inside an externally owned native PDO transaction; use a DBLayer-managed transaction or an explicit caller-owned cache policy.',
            );
        }

        $start = microtime(true);
        $success = false;
        $rowsAffected = null;
        $attempts = 0;
        $failure = null;
        $this->dispatchQueryExecutingEvent($sql, $bindings);

        try {
            [$result, $rowsAffected] = $this->runRetryableOperation(
                $sql,
                $bindings,
                $isWrite,
                $operation,
                $start,
                $attempts,
            );
            $success = true;

            return $result;
        } catch (Throwable $e) {
            $failure = $e;

            throw $e;
        } finally {
            $durationMs = (microtime(true) - $start) * 1_000.0;
            $this->recordPerformanceSample($durationMs, $success);

            if ($success) {
                $this->dispatchQueryExecutedEvent($sql, $bindings, $durationMs, $rowsAffected);
            } elseif ($failure instanceof Throwable) {
                $this->dispatchQueryFailedEvent(
                    $sql,
                    $bindings,
                    $durationMs,
                    $failure,
                    max(1, $attempts),
                );
            }
        }
    }

    /**
     * @param array<int|string,mixed> $bindings
     * @return array<int,array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function fetchAllFromKnownTypeStatement(
        string $sql,
        array $bindings,
        QueryType $type,
        SqlOrigin $origin = SqlOrigin::RAW,
    ): array {
        $statement = $this->executeKnownType($sql, $bindings, $type, $origin);

        /** @var array<int,array<string,mixed>> $rows */
        $rows = $this->fetchAllRows($statement, $this->fetchMode);

        return $rows;
    }

    /**
     * @param array<int|string,mixed> $bindings
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    private function markExecutionSuccess(float $start, bool $isWrite, string $sql, array $bindings): void
    {
        $this->recordQuery($isWrite);

        // A synchronous PDO mutation that returned successfully has already
        // completed. Reporting a cooperative elapsed-time timeout here would
        // invite callers to retry a mutation that may have committed.
        if (!$isWrite && $this->queryBudgetActive) {
            $this->assertWithinQueryBudget($start);
        }

        $this->recordPretend($sql, $bindings);
    }

    /**
     * @param array<int|string,mixed> $bindings
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function recoverFromExecutionFailure(
        PDOException $exception,
        int $attempt,
        string $sql,
        array $bindings,
        PDO $pdo,
        bool $isWrite,
    ): PDO {
        if (!$this->shouldRetryQuery($exception, $attempt, $sql, $bindings, $isWrite)) {
            $this->stats['errors']++;
            $this->recordPretend($sql, $bindings);

            throw ConnectionException::queryFailed($sql, $exception->getMessage());
        }

        if (!$this->isConnectionError($exception)) {
            return $pdo;
        }

        $this->handleReconnectForPdo($pdo);

        return $isWrite ? $this->getPdo() : $this->getReadPdo();
    }

    private function resetRequestRuntimeState(): void
    {
        $this->recordsModified = false;
        $this->queryTimeoutMs = null;
        $this->queryDeadlineAt = null;
        $this->queryCancellationChecker = null;
        $this->runwireContextProvider = null;
        $this->queryBudgetActive = false;
        $this->queryRetryPolicy = null;
        $this->queryRecorder = null;
        $this->pretending = false;
        $this->queryEventsEnabled = true;
        $this->queryCommentContext = $this->config->getQueryCommentContext();
        $this->fetchMode = PDO::FETCH_ASSOC;
    }
}
