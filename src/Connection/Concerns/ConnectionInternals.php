<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection\Concerns;

use Infocyph\CacheLayer\Cache\Adapter\ArrayCacheAdapter;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheInterface;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\Connection\PrivateQueryCacheLockProvider;
use Infocyph\DBLayer\Connection\ReadReplicaSessionPolicy;
use Infocyph\DBLayer\Connection\SqlStatementInspector;
use Infocyph\DBLayer\Driver\MySQLFamily\AbstractMySqlFamilyDriver;
use Infocyph\DBLayer\Driver\PostgreSQL\PostgreSQLDriver;
use Infocyph\DBLayer\Driver\SQLite\SQLiteDriver;
use Infocyph\DBLayer\Events\Events;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Exceptions\SecurityException;
use Infocyph\DBLayer\Query\Core\SqlOrigin;
use Infocyph\DBLayer\Query\Executor;
use Infocyph\DBLayer\Security\Security;
use Infocyph\DBLayer\Transaction\TransactionManager;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

trait ConnectionInternals
{
    /**
     * Whether the current query-result cache was created privately by DBLayer.
     */
    private bool $ownsQueryCache = false;

    /**
     * Query-result cache owned by this connection instance.
     */
    private ?CacheInterface $queryCache = null;

    /** @var (\Closure(): CacheInterface)|null */
    private ?\Closure $queryCacheResolver = null;

    private bool $resolvingQueryCache = false;

    /**
     * Fail fast at a cache/stream/runtime checkpoint.
     *
     * @internal Used by DBLayer-owned higher-level execution paths.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     */
    public function assertQueryCheckpoint(float $startedAt): void
    {
        $this->assertPoolConnection();
        $binding = $this->runwireOperationBinding();
        if ($binding !== null) {
            $this->runWithRunwireBinding($binding, fn() => $this->assertQueryCheckpoint($startedAt));

            return;
        }

        if (!$this->queryBudgetActive) {
            return;
        }

        $this->assertNotCancelled();
        $this->assertWithinQueryBudget($startedAt);
    }

    /**
     * Disconnect write and read handles and reset request-scoped state.
     */
    public function disconnect(): void
    {
        // Retain both handles until their owning properties and cached statements
        // have been detached. PDO_SQLSRV can throw during native destruction.
        $handles = [$this->pdo, $this->readPdo];
        $statements = $this->statementCache;
        $this->pdo = null;
        $this->effectiveWriterConfig = null;
        $this->readPdo = null;
        $this->clearStatementCache();
        foreach (['write', 'read'] as $bucket) {
            while (($statement = array_pop($statements[$bucket])) !== null) {
                try {
                    try {
                        $statement->closeCursor();
                    } finally {
                        unset($statement);
                    }
                } catch (Throwable) {
                    // Neither cursor close nor statement destruction may prevent handle disposal.
                }
            }
        }
        foreach ([0, 1] as $index) {
            try {
                $this->releaseNativeHandle($handles[$index]);
            } catch (Throwable) {
                // Failed rollback or native close must not mask the transaction failure.
            }
        }
        $this->replicaSelector->reset();
        $this->cacheSessionChanged = false;
        $this->cacheMemoryIdentity = null;
        $this->resetCacheIdentityFingerprints();
        $this->recordsModified = false;
        $this->transactionManager = null;
        $this->resetRequestRuntimeState();

        if ($this->ownsQueryCache) {
            $this->queryCache = null;
            $this->ownsQueryCache = false;
        }
    }

    /**
     * Get read PDO connection (for read/write splitting).
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    public function getReadPdo(): PDO
    {
        $this->assertPoolConnection();
        if ($this->shouldUseWritePdoForRead()) {
            return $this->getPdo();
        }

        if (!$this->config->hasReadConfig()) {
            return $this->getPdo();
        }

        if ($this->readPdo === null) {
            $this->connectRead();
        } else {
            try {
                $this->verifyReadEndpoint($this->readPdo);
            } catch (PDOException|ConnectionException $failure) {
                $this->dispatchConnectionFailure(false, 1, $failure);
                $this->clearStatementCacheBucket(false);
                $this->readPdo = null;
            }
        }

        return $this->readPdo ?? $this->getPdo();
    }

    /**
     * Whether row/fetch checkpoints have any active query budget to enforce.
     *
     * @internal
     */
    public function hasActiveQueryBudget(): bool
    {
        return $this->queryBudgetActive || $this->runwireContextProvider !== null;
    }

    /**
     * Whether this connection already has a query-result cache configured.
     */
    public function hasQueryCache(): bool
    {
        return $this->queryCache !== null || $this->queryCacheResolver !== null;
    }

    /**
     * Resolve the query-result cache for this connection.
     *
     * Direct Connection users remain independent from the process-static DB
     * facade. A private memory cache is created only when cacheFor() is used
     * without an explicitly supplied shared CacheLayer backend.
     * @throws \LogicException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     */
    public function queryCache(): CacheInterface
    {
        if ($this->queryCache === null && $this->queryCacheResolver !== null) {
            if ($this->resolvingQueryCache) {
                throw new \LogicException('Recursive query cache resolution is not supported.');
            }
            $this->resolvingQueryCache = true;

            try {
                $this->queryCache = ($this->queryCacheResolver)();
                $this->queryCacheResolver = null;
            } finally {
                $this->resolvingQueryCache = false;
            }
        }

        if ($this->queryCache === null) {
            $this->queryCache = new Cache(
                new ArrayCacheAdapter('dblayer'),
                new PrivateQueryCacheLockProvider(),
                namespace: 'dblayer',
            );
            $this->ownsQueryCache = true;
        }

        return $this->queryCache;
    }

    /**
     * Bind or clear the query-result cache for this exact connection instance.
     */
    public function setQueryCache(?CacheInterface $cache): self
    {
        $this->queryCache = $cache;
        $this->queryCacheResolver = null;
        $this->ownsQueryCache = false;

        return $this;
    }

    /**
     * Defer an externally owned cache until the first cache read or invalidation.
     *
     * The successful result is retained like setQueryCache(); failed resolutions
     * can be retried. Connection setup and cleanup never invoke the resolver.
     *
     * @param callable(): CacheInterface $resolver
     */
    public function setQueryCacheResolver(callable $resolver): self
    {
        $this->queryCacheResolver = \Closure::fromCallable($resolver);
        $this->queryCache = null;
        $this->ownsQueryCache = false;

        return $this;
    }

    /**
     * Build an optional SQL comment prefix for observability context.
     */
    private function applyQueryComment(string $sql): string
    {
        if (!$this->config->shouldUseQueryComments()) {
            return $sql;
        }

        $context = $this->normalizeCommentContext($this->queryCommentContext);

        if ($context === []) {
            return $sql;
        }

        $parts = [];

        foreach ($context as $key => $value) {
            $parts[] = $key . '=' . $value;
        }

        $payload = implode(' ', $parts);
        $maxLength = $this->config->getQueryCommentMaxLength();
        $marker = 'dblayer ';
        $payloadBudget = max(0, $maxLength - strlen($marker));

        if (strlen($payload) > $payloadBudget) {
            $payload = substr($payload, 0, $payloadBudget);
        }

        // Validate and emit only fixed-alphabet bytes after truncation, never
        // caller-owned SQL text. Invalid metadata leaves the original SQL intact.
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_.:@/= -';
        $comment = '';
        $length = strlen($payload);
        for ($index = 0; $index < $length; $index++) {
            $position = strpos($alphabet, $payload[$index]);
            if ($position === false) {
                return $sql;
            }
            $comment .= $alphabet[$position];
        }

        return '/* ' . $marker . $comment . ' */ ' . $sql;
    }

    /**
     * Apply best-effort driver-native statement timeout for one PDO handle.
     */
    private function applyServerSideTimeoutToPdo(?PDO $pdo): void
    {
        if (!$pdo instanceof PDO) {
            return;
        }

        $this->driver->applyStatementTimeout($pdo, $this->queryTimeoutMs ?? 0);
    }

    /**
     * Fail fast when cooperative cancellation requests query abort.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    private function assertNotCancelled(): void
    {
        $checker = $this->queryCancellationChecker;
        if ($checker !== null && $checker()) {
            throw ConnectionException::queryCancelled();
        }
    }

    /**
     * Clear statement cache for all read/write buckets.
     */
    /** @throws ConnectionException */
    private function assertPoolConnection(): void
    {
        if ($this->retiredPoolConnection) {
            throw ConnectionException::invalidConfiguration('This pooled connection lease is no longer active.');
        }
    }

    /**
     * Fail when active timeout/deadline budgets are exceeded.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    private function assertWithinQueryBudget(float $startedAt): void
    {
        $deadline = $this->resolveEffectiveDeadlineAt($startedAt);
        if ($deadline === null) {
            return;
        }

        $now = microtime(true);
        if ($now > $deadline) {
            throw ConnectionException::queryTimeout($now - $startedAt);
        }
    }

    /**
     * @param PDOStatement<mixed> $statement
     */
    private function bindScalarParameter(PDOStatement $statement, int|string $parameter, mixed $value): void
    {
        $type = match (true) {
            is_int($value) => PDO::PARAM_INT,
            is_bool($value) => PDO::PARAM_BOOL,
            $value === null => PDO::PARAM_NULL,
            default => PDO::PARAM_STR,
        };

        // PDO has no float parameter type. Preserve binary64 at its string boundary.
        $statement->bindValue($parameter, is_float($value) ? sprintf('%.17H', $value) : $value, $type);
    }

    private function clearStatementCache(): void
    {
        $this->clearStatementCacheBucket(true);
        $this->clearStatementCacheBucket(false);
    }

    /**
     * Clear statement cache for one bucket.
     */
    private function clearStatementCacheBucket(bool $isWrite): void
    {
        if ($isWrite) {
            $this->statementCache['write'] = [];
            $this->statementCachePdoIds['write'] = null;

            return;
        }

        $this->statementCache['read'] = [];
        $this->statementCachePdoIds['read'] = null;
    }

    /** @param PDOStatement<mixed> $statement */
    private function closeFailedStatement(PDOStatement $statement): void
    {
        try {
            $statement->closeCursor();
        } catch (Throwable) {
            // Preserve the execution failure if cursor cleanup also fails.
        }
    }

    /**
     * Establish write database connection via the driver.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    private function connect(): void
    {
        $this->assertPoolConnection();
        $this->dispatchBeforeConnect(true);

        try {
            [$pdo, $config] = $this->openWriter();
            $this->poolSessionBaseline?->remember($pdo, $this->config->getDriver());
            $this->pdo = $pdo;
            $this->effectiveWriterConfig = $config;
            if ($config !== $this->config) {
                $this->resetCacheIdentityFingerprints();
            }
            $this->applyServerSideTimeoutToPdo($pdo);
            $this->syncStatementCachePdoBucket(true, $pdo);
            $this->dispatchAfterConnect(true);
        } catch (PDOException $e) {
            $exception = ConnectionException::connectionFailed(
                $this->config->getDriver(),
                $e->getMessage(),
            );
            $this->dispatchConnectionFailure(true, 1, $exception);

            throw $exception;
        }
    }

    /**
     * Establish read replica connection via the driver.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    private function connectRead(): void
    {
        $this->assertPoolConnection();
        $readConfigs = $this->config->getReadConfigs();

        if ($readConfigs === []) {
            $this->readPdo = null;
            $this->clearStatementCacheBucket(false);
            $this->replicaSelector->reset();

            return;
        }

        $this->dispatchBeforeConnect(false);

        try {
            [, $pdo] = $this->replicaSelector->resolve(
                $readConfigs,
                fn(array $readConfig): PDO => $this->createReadReplicaPdo($readConfig),
            );
            $this->readPdo = $pdo;
            $this->applyServerSideTimeoutToPdo($pdo);
            $this->syncStatementCachePdoBucket(false, $pdo);

            $this->poolSessionBaseline?->remember($pdo, $this->config->getDriver());
            $this->dispatchAfterConnect(false);
        } catch (PDOException|ConnectionException $e) {
            // Silent fallback to write connection; readPdo stays null.
            $this->dispatchConnectionFailure(false, 1, $e);
            $this->readPdo = null;
            $this->clearStatementCacheBucket(false);
        }
    }

    /**
     * Create an inert statement handle used in pretend mode.
     * @return PDOStatement<mixed>
     */
    private function createPretendStatement(bool $isWrite): PDOStatement
    {
        $sql = $isWrite ? 'select 0 as affected' : 'select 1 where 0 = 1';
        $statement = self::pretendPdo()->prepare($sql);
        $statement->execute();

        return $statement;
    }

    /**
     * Build one read-replica PDO from an override config fragment.
     *
     * @param array<string,mixed> $readConfig
     *
     * @throws \InvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \PDOException
     */
    private function createReadReplicaPdo(array $readConfig): PDO
    {
        $config = $this->endpointConfig($readConfig);
        $pdo = $this->driver->createPdo($config, true);
        ReadReplicaSessionPolicy::apply($config->getDriver(), $pdo, $config->shouldEnforceReadSessionReadOnly());
        $this->verifyReadEndpoint($pdo);

        return $pdo;
    }

    /**
     * Trigger lifecycle hooks after connect.
     */
    private function dispatchAfterConnect(bool $isWrite): void
    {
        foreach ($this->lifecycleHooks['afterConnect'] as $hook) {
            try {
                $hook($this, $isWrite);
            } catch (Throwable $error) {
                Events::reportDiagnostic('db.connection.after_connect', $error);
            }
        }
    }

    /**
     * Trigger lifecycle hooks after reconnect.
     */
    private function dispatchAfterReconnect(bool $isWrite, int $attempt): void
    {
        foreach ($this->lifecycleHooks['afterReconnect'] as $hook) {
            try {
                $hook($this, $isWrite, $attempt);
            } catch (Throwable $error) {
                Events::reportDiagnostic('db.connection.after_reconnect', $error);
            }
        }
    }

    /**
     * Trigger lifecycle hooks before connect.
     */
    private function dispatchBeforeConnect(bool $isWrite): void
    {
        foreach ($this->lifecycleHooks['beforeConnect'] as $hook) {
            try {
                $hook($this, $isWrite);
            } catch (Throwable $error) {
                Events::reportDiagnostic('db.connection.before_connect', $error);
            }
        }
    }

    /**
     * Trigger lifecycle hooks before reconnect.
     */
    private function dispatchBeforeReconnect(bool $isWrite, int $attempt): void
    {
        foreach ($this->lifecycleHooks['beforeReconnect'] as $hook) {
            try {
                $hook($this, $isWrite, $attempt);
            } catch (Throwable $error) {
                Events::reportDiagnostic('db.connection.before_reconnect', $error);
            }
        }
    }

    /**
     * Trigger lifecycle hooks for connection failures.
     */
    private function dispatchConnectionFailure(bool $isWrite, int $attempt, Throwable $error): void
    {
        foreach ($this->lifecycleHooks['onConnectionFailure'] as $hook) {
            try {
                $hook($this, $isWrite, $attempt, $error);
            } catch (Throwable $hookError) {
                Events::reportDiagnostic('db.connection.failure_hook', $hookError);
            }
        }
    }

    /**
     * @param array<string,mixed> $override
     * @throws ConnectionException|\InvalidArgumentException
     */
    private function endpointConfig(array $override): ConnectionConfig
    {
        if ($override === []) {
            return $this->config;
        }
        $merged = array_replace($this->config->toArray(), $override);
        unset($merged['read'], $merged['write']);

        return ConnectionConfig::fromArray($merged);
    }

    /**
     * @param array{queries_per_second:int,queries_per_minute:int} $limits
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     */
    private function enforceCustomRateLimiter(
        mixed $customLimiter,
        string $identifier,
        array $limits,
        int $perSecond,
        int $perMinute,
    ): bool {
        if (!is_object($customLimiter) || !is_callable($customLimiter)) {
            return false;
        }

        $allowed = $customLimiter($identifier, $limits);

        if ($allowed !== false) {
            return true;
        }

        $ttl = $perSecond > 0 ? 1 : 60;
        $max = $perSecond > 0 ? $perSecond : $perMinute;

        throw SecurityException::rateLimitExceeded($identifier, max(1, $max), $ttl);
    }

    /**
     * Apply configured query-rate limits when limits are enabled for this connection.
     *
     * @param array<string,mixed> $securityConfig
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    private function enforceRateLimitIfConfigured(array $securityConfig): void
    {
        $perSecond = $this->resolveRateLimitValue($securityConfig['queries_per_second'] ?? null);
        $perMinute = $this->resolveRateLimitValue($securityConfig['queries_per_minute'] ?? null);

        if ($perSecond <= 0 && $perMinute <= 0) {
            return;
        }

        $identifier = $this->resolveRateLimitIdentifier($securityConfig);
        $limits = [
            'queries_per_second' => max(0, $perSecond),
            'queries_per_minute' => max(0, $perMinute),
        ];

        $customLimiter = $securityConfig['rate_limit_callback'] ?? null;

        if ($this->enforceCustomRateLimiter($customLimiter, $identifier, $limits, $perSecond, $perMinute)) {
            return;
        }

        Security::checkRateLimit(
            $identifier,
            $limits,
        );
    }

    /**
     * Evict least-recently-used statements beyond configured max size.
     */
    private function evictStatementCacheIfNeeded(bool $isWrite, int $maxSize): void
    {
        $bucket = $isWrite ? 'write' : 'read';

        while (\count($this->statementCache[$bucket]) > $maxSize) {
            $oldest = array_key_first($this->statementCache[$bucket]);
            if ($oldest === null) {
                break;
            }

            unset($this->statementCache[$bucket][$oldest]);
        }
    }

    /**
     * Bind values and execute an already-prepared statement.
     *
     * @param array<int|string,mixed> $bindings
     * @param PDOStatement<mixed> $statement
     * @return PDOStatement<mixed>
     * @throws \Throwable
     */
    private function executePreparedStatement(PDOStatement $statement, array $bindings): PDOStatement
    {
        $resourceBindings = [];

        foreach ($bindings as $key => $value) {
            $parameter = is_int($key) ? $key + 1 : $key;

            if (is_resource($value)) {
                $resourceBindings[] = $value;
                $resourceIndex = \count($resourceBindings) - 1;
                if ($this->getDriverName() === 'mssql' && \defined('PDO::SQLSRV_ENCODING_BINARY')) {
                    $statement->bindParam(
                        $parameter,
                        $resourceBindings[$resourceIndex],
                        PDO::PARAM_LOB,
                        0,
                        \constant('PDO::SQLSRV_ENCODING_BINARY'),
                    );
                } else {
                    $statement->bindParam($parameter, $resourceBindings[$resourceIndex], PDO::PARAM_LOB);
                }

                continue;
            }

            $this->bindScalarParameter($statement, $parameter, $value);
        }

        try {
            $statement->execute();
        } catch (Throwable $failure) {
            // Exception traces can retain failed statements past rollback or retry.
            // Reset native state before either path reuses the connection.
            $this->closeFailedStatement($statement);

            throw $failure;
        }

        return $statement;
    }

    /**
     * Get the query executor for this connection.
     */
    private function getExecutor(): Executor
    {
        $this->executor ??= new Executor($this);

        return $this->executor;
    }

    /**
     * Get transaction manager for this connection.
     */
    private function getTransactionManager(): TransactionManager
    {
        $this->transactionManager ??= new TransactionManager();

        return $this->transactionManager;
    }

    /**
     * Decide which connection to reconnect based on the PDO instance.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function handleReconnectForPdo(PDO $pdo): void
    {
        $isRead = ($this->readPdo !== null && $pdo === $this->readPdo);

        $this->reconnect(!$isRead);
    }

    /**
     * Determine if any bindings contain stream/resources.
     *
     * @param array<int|string,mixed> $bindings
     */
    private function hasResourceBindings(array $bindings): bool
    {
        return array_any($bindings, static fn($value) => is_resource($value));
    }

    /**
     * Classify PDOExceptions that look like connection errors.
     */
    private function isConnectionError(PDOException $e): bool
    {
        $info = $e->errorInfo;

        if (is_array($info) && isset($info[0]) && is_string($info[0])) {
            $sqlState = $info[0];

            if (str_starts_with($sqlState, '08')) {
                return true;
            }
        }

        $code = (string) $e->getCode();

        // MySQL connection-related errors.
        if (in_array($code, ['2002', '2006', '2013'], true)) {
            return true;
        }

        // PostgreSQL connection-related errors.
        if (in_array($code, ['7', '57P01', '57P02', '57P03'], true)) {
            return true;
        }

        return false;
    }

    /**
     * Determine if query is a write operation.
     */
    private function isWriteQuery(string $sql): bool
    {
        $firstWord = SqlStatementInspector::leadingStatementKeyword($sql);

        if ($firstWord === '') {
            return false;
        }

        return in_array(
            $firstWord,
            [
                'INSERT',
                'UPDATE',
                'DELETE',
                'CREATE',
                'ALTER',
                'DROP',
                'TRUNCATE',
                'REPLACE',
                'MERGE',
                'CALL',
                'GRANT',
                'REVOKE',
                'ANALYZE',
                'VACUUM',
                'PRAGMA',
                'SET',
                'RESET',
                'USE',
                'ATTACH',
                'DETACH',
                'DISCARD',
                'EXEC',
                'EXECUTE',
                'REVERT',
                'LOCK',
                'UNLOCK',
            ],
            true,
        );
    }

    /**
     * Normalize query comment context values to safe key/value pairs.
     *
     * @param array<array-key,mixed> $context
     * @return array<string,string>
     */
    private function normalizeCommentContext(array $context): array
    {
        $normalized = [];

        foreach ($context as $key => $value) {
            $cleanKey = preg_replace('/[^a-z0-9_.:-]/i', '_', trim((string) $key));

            if (!is_string($cleanKey) || $cleanKey === '') {
                continue;
            }

            $cleanValue = $this->normalizeCommentValue($value);

            if ($cleanValue === '') {
                continue;
            }

            $normalized[$cleanKey] = $cleanValue;
        }

        return $normalized;
    }

    /**
     * Normalize one query comment scalar value.
     */
    private function normalizeCommentValue(mixed $value): string
    {
        if (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        } elseif ($value === null) {
            $value = 'null';
        } elseif (is_scalar($value)) {
            $value = (string) $value;
        } elseif ($value instanceof \Stringable) {
            $value = (string) $value;
        } else {
            return '';
        }

        $clean = preg_replace('/[^a-z0-9_.:@\\/-]/i', '_', trim($value));

        return is_string($clean) ? $clean : '';
    }

    private function observeRawSessionChange(string $sql): void
    {
        if ($this->pretending || (!$this->poolManaged && !$this->hasQueryCache())) {
            return;
        }
        $keyword = SqlStatementInspector::leadingStatementKeyword($sql);
        if (in_array($keyword, ['SET', 'RESET', 'USE', 'ATTACH', 'DETACH', 'DISCARD', 'EXEC', 'EXECUTE', 'REVERT', 'CALL', 'LISTEN', 'LOCK', 'PREPARE'], true)
            || ($keyword === 'CREATE' && preg_match('/\bTEMP(?:ORARY)?\b|#/i', $sql) === 1)
            || ($keyword === 'PRAGMA' && str_contains($sql, '='))
            || preg_match('/\b(?:GET_LOCK|PG_(?:TRY_)?ADVISORY_LOCK(?:_SHARED)?|SET_CONFIG)\s*\(/i', $sql) === 1) {
            $this->markSessionChanged();
        }
    }

    /**
     * @return array{PDO,ConnectionConfig}
     * @throws ConnectionException|PDOException|\InvalidArgumentException
     */
    private function openWriter(): array
    {
        $strategy = $this->config->get('write_strategy', 'random');
        $overrides = $this->config->getWriteConfigs() ?: [[]];
        $candidates = match ($strategy) {
            'random' => [$overrides[array_rand($overrides)]],
            'primary_only' => [$overrides[0]],
            default => $overrides,
        };
        $strictRole = $strategy === 'ordered' || $this->config->get('validate_endpoint_roles') === true;

        foreach ($candidates as $override) {
            $config = $this->endpointConfig($override);

            try {
                $pdo = $this->driver->createPdo($config, false);
                if ($strictRole) {
                    ReadReplicaSessionPolicy::assertRole($pdo, $config->getDriver(), writer: true);
                }

                return [$pdo, $config];
            } catch (PDOException|ConnectionException $failure) {
                if ($strategy !== 'ordered') {
                    throw $failure;
                }
            }
        }

        throw ConnectionException::invalidConfiguration('No configured endpoint passed native writer validation.');
    }

    /**
     * Validate policy controls and apply the configured query comment.
     *
     * @param array<int|string,mixed> $bindings
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    private function prepareSqlForExecution(
        string $sql,
        array $bindings,
        SqlOrigin $origin = SqlOrigin::RAW,
    ): string {
        $securityConfig = $this->config->securityConfig();

        if ($this->securityChecks) {
            if ($origin === SqlOrigin::RAW) {
                Security::validateQuery($sql, $bindings, $securityConfig);
            } else {
                Security::validateGeneratedQuery($sql, $bindings, $securityConfig);
            }
        }

        $this->enforceRateLimitIfConfigured($securityConfig);

        return $this->applyQueryComment($sql);
    }

    /**
     * Prepare statement with optional statement cache lookup.
     *
     * @param array<int|string,mixed> $bindings
     * @return PDOStatement<mixed>
     */
    private function prepareStatementForExecution(
        PDO $pdo,
        string $sql,
        array $bindings,
        bool $isWrite,
        ?string $cacheFingerprintSql = null,
    ): PDOStatement {
        if (
            !$this->config->shouldUseStatementCache()
            || ($maxSize = $this->config->statementCacheSize()) <= 0
            || $this->managedTransactionLevel() > 0
            || $this->hasResourceBindings($bindings)
        ) {
            return $pdo->prepare($sql);
        }

        $this->syncStatementCachePdoBucket($isWrite, $pdo);
        $stableSql = $cacheFingerprintSql ?? $this->stripLeadingCommentPrefix($sql);
        $fingerprint = hash('sha3-256', $stableSql);
        $bucket = $isWrite ? 'write' : 'read';
        $cached = $this->statementCache[$bucket][$fingerprint] ?? null;

        if ($cached instanceof PDOStatement) {
            if (
                $this->activeStatementCursors !== []
                && isset($this->activeStatementCursors[spl_object_id($cached)])
            ) {
                return $pdo->prepare($sql);
            }

            $cached->closeCursor();
            unset($this->statementCache[$bucket][$fingerprint]);
            $this->statementCache[$bucket][$fingerprint] = $cached;

            return $cached;
        }

        $statement = $pdo->prepare($sql);
        $this->statementCache[$bucket][$fingerprint] = $statement;
        $this->evictStatementCacheIfNeeded($isWrite, $maxSize);

        return $statement;
    }

    /**
     * Record a performance sample into HealthCheck, if attached.
     */
    private function recordPerformanceSample(float $durationMs, bool $success): void
    {
        if ($this->healthCheck !== null) {
            $this->healthCheck->recordSample($durationMs, $success);
        }
    }

    /**
     * Record a query for pretend mode if enabled.
     *
     * @param array<int|string,mixed> $bindings
     */
    private function recordPretend(string $sql, array $bindings): void
    {
        if ($this->queryRecorder !== null) {
            ($this->queryRecorder)($sql, $bindings);
        }
    }

    /**
     * Record an inert execution without allocating a native operation callback.
     * @param array<int|string,mixed> $bindings
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    private function recordPretendExecution(string $sql, array $bindings): void
    {
        $this->assertNotCancelled();
        $this->recordPretend($sql, $bindings);
    }

    /**
     * Record query statistics based on read/write classification.
     */
    private function recordQuery(bool $isWrite): void
    {
        $this->stats['queries']++;

        if ($isWrite) {
            $this->stats['writes']++;
            $this->recordsModified = true;
        } else {
            $this->stats['reads']++;
        }
    }

    private function refreshQueryBudgetActive(): void
    {
        $this->queryBudgetActive = $this->queryCancellationChecker !== null
            || $this->queryDeadlineAt !== null
            || $this->queryTimeoutMs !== null;
    }

    /**
     * Roll back an active detached handle and always release native ownership.
     * PDO_SQLSRV may also throw during destruction after transport failure.
     *
     * @param-out null $handle
     * @throws PDOException
     */
    private function releaseNativeHandle(?PDO &$handle): void
    {
        try {
            if ($handle?->inTransaction() === true) {
                $handle->rollBack();
            }
        } finally {
            $handle = null;
        }
    }

    /**
     * Resolve the effective query deadline from absolute and relative budgets.
     */
    private function resolveEffectiveDeadlineAt(float $startedAt): ?float
    {
        $deadlineAt = $this->queryDeadlineAt;

        if ($this->queryTimeoutMs === null) {
            return $deadlineAt;
        }

        $relativeDeadline = $startedAt + ((float) $this->queryTimeoutMs / 1_000.0);

        if ($deadlineAt === null) {
            return $relativeDeadline;
        }

        return min($deadlineAt, $relativeDeadline);
    }

    /**
     * Resolve logical rate-limit identifier for this connection.
     *
     * @param array<string,mixed> $securityConfig
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    private function resolveRateLimitIdentifier(array $securityConfig): string
    {
        $custom = $securityConfig['rate_limit_key'] ?? null;
        if (is_string($custom) && trim($custom) !== '') {
            return trim($custom);
        }

        $rawHost = $this->config->get('host');
        $host = is_string($rawHost) && $rawHost !== '' ? $rawHost : 'local';
        $database = $this->config->getDatabase();
        $pid = \getmypid();
        $pid = $pid === false ? '0' : (string) $pid;

        return strtolower(
            implode(':', [
                'dblayer',
                $this->config->getDriver(),
                $host,
                $database,
                $pid,
            ]),
        );
    }

    private function resolveRateLimitValue(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function resolveRowsAffectedFromExecutionResult(mixed $result, bool $isWrite): ?int
    {
        if (!$isWrite) {
            return null;
        }

        if ($result instanceof PDOStatement) {
            return max(0, $result->rowCount());
        }

        if (is_int($result)) {
            return max(0, $result);
        }

        return null;
    }

    /**
     * @template TResult
     * @param array<int|string,mixed> $bindings
     * @param callable(PDO):TResult $operation
     * @param list<string> $claimCacheTags
     * @return array{0:TResult,1:int|null}
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function runRetryableOperation(
        string $sql,
        array $bindings,
        bool $isWrite,
        callable $operation,
        float $start,
        int &$attemptsUsed,
        bool $atomicClaim,
        array $claimCacheTags,
        bool $forceWriter,
    ): array {
        if ($this->queryBudgetActive) {
            $this->assertNotCancelled();
            $this->assertWithinQueryBudget($start);
        }

        $useWriter = $isWrite || $forceWriter;
        $pdo = $useWriter ? $this->getPdo() : $this->getReadPdo();
        $attempt = 0;

        while (true) {
            $attempt++;
            $attemptsUsed = $attempt;

            if ($this->queryBudgetActive) {
                $this->assertNotCancelled();
                $this->assertWithinQueryBudget($start);
            }

            try {
                $result = $operation($pdo);
            } catch (PDOException $e) {
                $pdo = $this->recoverFromExecutionFailure(
                    $e,
                    $attempt,
                    $sql,
                    $bindings,
                    $pdo,
                    $useWriter,
                    $atomicClaim,
                );

                continue;
            }

            // Cache work and post-execution accounting must not re-enter the native retry path.
            $this->markExecutionSuccess($start, $isWrite, $sql, $bindings, $claimCacheTags, $atomicClaim ? $result === 1 : null);
            $rowsAffected = $this->resolveRowsAffectedFromExecutionResult($result, $isWrite);

            return [$result, $rowsAffected];
        }
    }

    /**
     * Execute a prepared statement on a given PDO instance.
     *
     * @param array<int|string,mixed> $bindings
     * @return PDOStatement<mixed>
     * @throws \Throwable
     */
    private function runStatement(
        PDO $pdo,
        string $sql,
        array $bindings,
        bool $isWrite,
        ?string $cacheFingerprintSql = null,
    ): PDOStatement {
        $statement = $this->prepareStatementForExecution(
            $pdo,
            $sql,
            $bindings,
            $isWrite,
            $cacheFingerprintSql,
        );

        return $this->executePreparedStatement($statement, $bindings);
    }

    /**
     * Sanitize native/session state before this connection is reused.
     */
    private function sanitizeRuntimeStateForReuse(): bool
    {
        if ($this->ownsQueryCache) {
            $this->queryCache = null;
            $this->ownsQueryCache = false;
        }

        try {
            foreach ([$this->pdo, $this->readPdo] as $pdo) {
                if ($pdo === null) {
                    continue;
                }
                $this->poolSessionBaseline?->assertReusable($pdo, $this->config->getDriver());
                if ($this->driver instanceof SQLiteDriver) {
                    SQLiteDriver::restoreConstraintEnforcement($pdo);
                } elseif ($this->driver instanceof AbstractMySqlFamilyDriver) {
                    $this->driver->restoreConstraintEnforcement($pdo);
                } elseif ($this->driver instanceof PostgreSQLDriver) {
                    PostgreSQLDriver::restoreConstraintEnforcement($pdo);
                }
            }
            $this->syncServerSideStatementTimeouts();
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    /**
     * Decide whether a failed query attempt should be retried.
     *
     * @param array<int|string,mixed> $bindings
     */
    private function shouldRetryQuery(
        PDOException $e,
        int $attempt,
        string $sql,
        array $bindings,
        bool $isWrite = false,
    ): bool {
        if ($attempt >= self::MAX_QUERY_RETRY_ATTEMPTS || ($isWrite && $this->isConnectionError($e))) {
            return false;
        }

        if ($this->managedTransactionLevel() > 0 || ($this->pdo?->inTransaction() ?? false)) {
            return false;
        }

        if ($this->queryRetryPolicy !== null) {
            return (bool) ($this->queryRetryPolicy)($e, $attempt, $sql, $bindings);
        }

        if ($isWrite) {
            return false;
        }

        if ($this->isConnectionError($e)) {
            // Backward-compatible default: a single reconnect retry.
            return $attempt < 2;
        }

        return false;
    }

    /**
     * Determine whether reads should use the write PDO.
     */
    private function shouldUseWritePdoForRead(): bool
    {
        if ($this->managedTransactionLevel() > 0) {
            return true;
        }

        if (!$this->config->isSticky()) {
            return false;
        }

        return $this->recordsModified;
    }

    /**
     * Strip one leading SQL comment prefix used by DBLayer query-context injection.
     */
    private function stripLeadingCommentPrefix(string $sql): string
    {
        $trimmed = ltrim($sql);

        if (!str_starts_with($trimmed, '/*')) {
            return $sql;
        }

        $closing = strpos($trimmed, '*/');

        if ($closing === false) {
            return $sql;
        }

        return ltrim(substr($trimmed, $closing + 2));
    }

    /**
     * Synchronize server-side statement timeout for already-open PDO handles.
     */
    private function syncServerSideStatementTimeouts(): void
    {
        $this->applyServerSideTimeoutToPdo($this->pdo);
        $this->applyServerSideTimeoutToPdo($this->readPdo);
    }

    /**
     * Ensure statement cache bucket maps to the currently active PDO handle.
     */
    private function syncStatementCachePdoBucket(bool $isWrite, PDO $pdo): void
    {
        $bucket = $isWrite ? 'write' : 'read';
        $id = spl_object_id($pdo);
        $cachedId = $this->statementCachePdoIds[$bucket];

        if ($cachedId === $id) {
            return;
        }

        $this->clearStatementCacheBucket($isWrite);
        $this->statementCachePdoIds[$bucket] = $id;
    }

    /** @throws ConnectionException|PDOException */
    private function verifyReadEndpoint(PDO $pdo): void
    {
        $driver = $this->config->getDriver();
        if ($this->config->get('validate_endpoint_roles') === true) {
            ReadReplicaSessionPolicy::assertRole($pdo, $driver, writer: false);
        }
        $lag = $this->config->get('read_max_lag_seconds');
        if (is_int($lag) || is_float($lag)) {
            ReadReplicaSessionPolicy::assertLag($pdo, $driver, (float) $lag);
        }
    }
}
