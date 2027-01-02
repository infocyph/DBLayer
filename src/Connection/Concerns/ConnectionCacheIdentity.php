<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection\Concerns;

use Infocyph\CacheLayer\Cache\CacheInterface;
use Infocyph\DBLayer\Events\Events;
use Infocyph\DBLayer\Exceptions\CacheException;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Query\Core\QueryPayload;
use Throwable;
use WeakMap;

/**
 * Stable cache visibility and dependency identities for one connection.
 */
trait ConnectionCacheIdentity
{
    /** @var WeakMap<CacheInterface,array{tags:list<string>|false,token:\stdClass}>|null */
    private static ?WeakMap $failedInvalidations = null;

    private ?string $cacheDependencyFingerprintMemo = null;

    private ?string $cacheMemoryIdentity = null;

    private ?string $cacheScopeFingerprintMemo = null;

    private bool $cacheSessionChanged = false;

    /**
     * Bounded memo for the common structured-table tag path.
     *
     * @var array<string,string>
     */
    private array $cacheTableTagMemo = [];

    /**
     * @internal
     * @throws Throwable
     */
    public function allowsResultCache(?string $position): bool
    {
        if ($this->retiredPoolConnection || $this->cacheSessionChanged || ($position !== '' && ($position !== null || $this->config->hasReadConfig()))) {
            return false;
        }
        if (self::$failedInvalidations === null) {
            return true;
        }
        $cache = $this->queryCache();
        $failed = self::$failedInvalidations[$cache]['tags'] ?? [];
        if ($failed === false) {
            return false;
        }
        if ($failed === []) {
            return true;
        }

        try {
            $this->invalidateCache($cache, $failed);

            return !isset(self::$failedInvalidations[$cache]);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Build the non-sensitive identity used only for shared data dependencies.
     *
     * Result visibility remains isolated by cacheScopeFingerprint(). Dependency
     * identity deliberately excludes username/cache_scope so a write performed
     * through another role or visibility scope invalidates the same physical
     * table. cache_dependency_scope can distinguish deployments sharing a cache.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public function cacheDependencyFingerprint(): string
    {
        if ($this->cacheDependencyFingerprintMemo !== null) {
            return $this->cacheDependencyFingerprintMemo;
        }

        $dependencyScope = $this->config->get('cache_dependency_scope');
        $deployment = is_string($dependencyScope) && $dependencyScope !== ''
            ? $dependencyScope
            : $this->name . "\0" . $this->cacheEndpoint($this->config);

        if ($this->getDriverName() === 'sqlite' && $this->getDatabaseName() === ':memory:') {
            $deployment .= "\0" . ($this->cacheMemoryIdentity ??= bin2hex(random_bytes(12)));
        }

        return $this->cacheDependencyFingerprintMemo = substr(hash('sha256', implode("\0", [
            'v3',
            $deployment,
            $this->getDriverName(),
            $this->getDatabaseName(),
            $this->tablePrefix,
        ])), 0, 32);
    }

    /**
     * Build the versioned, non-sensitive result-cache visibility identity.
     *
     * Rotate result keys with dependency tags so old tagged entries cannot survive
     * a dependency-identity migration without their corresponding invalidations.
     *
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    public function cacheScopeFingerprint(): string
    {
        if ($this->cacheScopeFingerprintMemo !== null) {
            return $this->cacheScopeFingerprintMemo;
        }

        if ($this->config->getWriteConfigs() !== []) {
            $this->getPdo();
        }
        $writer = $this->effectiveWriterConfig ?? $this->config;
        $schema = $writer->get('schema');
        $username = $writer->get('username');
        $explicitScope = $this->config->get('cache_scope');
        $driver = $this->getDriverName();

        return $this->cacheScopeFingerprintMemo = substr(hash('sha3-256', implode("\0", [
            'v6',
            $this->cacheDependencyFingerprint(),
            $this->name,
            $driver,
            $this->getDatabaseName(),
            $this->tablePrefix,
            $this->cacheEndpoint($writer),
            is_string($schema) ? $schema : '',
            is_string($username) ? $username : '',
            is_string($explicitScope) ? $explicitScope : '',
        ])), 0, 32);
    }

    /**
     * Build a stable non-sensitive CacheLayer tag for a structured table dependency.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public function cacheTableTag(string $table, ?string $suffix = null): string
    {
        $memoizable = $suffix === null || $suffix === '';
        if ($memoizable && isset($this->cacheTableTagMemo[$table])) {
            return $this->cacheTableTagMemo[$table];
        }

        $normalizedTable = strtolower(trim($table));
        $schema = ($this->effectiveWriterConfig ?? $this->config)->get('schema');

        $separator = strrpos($normalizedTable, '.');
        if ($this->getDriverName() === 'sqlite') {
            // Unqualified SQLite names can resolve to temp, main or an attached database.
            $normalizedTable = $separator === false ? $normalizedTable : substr($normalizedTable, $separator + 1);
        } elseif ($separator === false && is_string($schema) && $schema !== '') {
            $normalizedTable = strtolower($schema) . '.' . $normalizedTable;
        }

        $dependency = $memoizable
            ? $normalizedTable
            : $normalizedTable . "\0" . $suffix;
        $tag = 'db.' . $this->cacheDependencyFingerprint() . '.table.' . hash('xxh3', $dependency);

        if ($memoizable && count($this->cacheTableTagMemo) < 64) {
            $this->cacheTableTagMemo[$table] = $tag;
        }

        return $tag;
    }

    /** Declare an external native session change before using this connection again. */
    public function markSessionChanged(): void
    {
        $this->cacheSessionChanged = true;
    }

    /**
     * Execute one trusted native mutation with explicit cache dependencies.
     *
     * @param array<int|string,mixed> $bindings
     * @param non-empty-list<string> $tables
     * @throws Throwable
     */
    public function statementWithDependencies(string $sql, array $bindings, array $tables): bool
    {
        if (!$this->isWriteQuery($sql)) {
            throw ConnectionException::invalidConfiguration('Explicit mutation dependencies require a writing statement.');
        }
        if ($this->config->getWriteConfigs() !== [] && !$this->pretending) {
            $this->getPdo();
        }
        $tags = array_map(fn(string $table): string => $this->cacheTableTag(QueryPayload::validatedIdentifier($table)), $tables);

        try {
            $executed = $this->statement($sql, $bindings);
        } catch (Throwable $primary) {
            try {
                $this->invalidateQueryCacheTagsAfterCommit($tags);
            } catch (Throwable $cleanup) {
                Events::reportDiagnostic('db.cache.mutation_invalidation', $cleanup);
            }

            throw $primary;
        }
        $this->invalidateQueryCacheTagsAfterCommit($tags);

        return $executed;
    }

    private function cacheEndpoint(\Infocyph\DBLayer\Connection\ConnectionConfig $config): string
    {
        $parts = [];
        foreach (['host', 'port', 'unix_socket'] as $key) {
            $value = $config->get($key);
            $parts[] = is_int($value) || is_string($value) ? (string) $value : '';
        }

        return implode("\0", $parts);
    }

    /**
     * @param list<string> $tags
     * @throws Throwable
     */
    private function invalidateCache(CacheInterface $cache, array $tags): void
    {
        $recovery = self::$failedInvalidations[$cache] ?? null;
        $pending = $recovery['tags'] ?? [];
        $combined = $pending === false ? $tags : array_values(array_unique([...$pending, ...$tags]));

        try {
            if (!$cache->invalidateTags($combined)) {
                throw new CacheException('Query cache invalidation failed after the database write.');
            }
            if ($pending !== false && $recovery !== null && self::$failedInvalidations?->offsetExists($cache)
                && self::$failedInvalidations[$cache]['token'] === $recovery['token']) {
                unset(self::$failedInvalidations[$cache]);
            }
        } catch (Throwable $error) {
            self::$failedInvalidations ??= new WeakMap();
            $latest = self::$failedInvalidations[$cache]['tags'] ?? [];
            $combined = $latest === false ? $combined : array_values(array_unique([...$latest, ...$combined]));
            self::$failedInvalidations[$cache] = [
                'tags' => $pending === false || $latest === false || count($combined) > 128 ? false : $combined,
                'token' => new \stdClass(),
            ];

            throw $error;
        }
    }

    private function resetCacheIdentityFingerprints(): void
    {
        $this->cacheDependencyFingerprintMemo = null;
        $this->cacheScopeFingerprintMemo = null;
        $this->cacheTableTagMemo = [];
    }
}
