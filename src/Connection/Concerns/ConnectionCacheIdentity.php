<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection\Concerns;

/**
 * Stable cache visibility and dependency identities for one connection.
 */
trait ConnectionCacheIdentity
{
    private ?string $cacheDependencyFingerprintMemo = null;

    private ?string $cacheScopeFingerprintMemo = null;

    /**
     * Bounded memo for the common structured-table tag path.
     *
     * @var array<string,string>
     */
    private array $cacheTableTagMemo = [];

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

        return $this->cacheDependencyFingerprintMemo = substr(hash('sha256', implode("\0", [
            'v2',
            $this->name,
            $this->getDriverName(),
            $this->getDatabaseName(),
            $this->tablePrefix,
            is_string($dependencyScope) ? $dependencyScope : '',
        ])), 0, 32);
    }

    /**
     * Build the versioned, non-sensitive result-cache visibility identity.
     *
     * Rotate result keys with dependency tags so old tagged entries cannot survive
     * a dependency-identity migration without their corresponding invalidations.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public function cacheScopeFingerprint(): string
    {
        if ($this->cacheScopeFingerprintMemo !== null) {
            return $this->cacheScopeFingerprintMemo;
        }

        $schema = $this->config->get('schema');
        $username = $this->config->get('username');
        $explicitScope = $this->config->get('cache_scope');
        $driver = $this->getDriverName();

        return $this->cacheScopeFingerprintMemo = substr(hash('sha3-256', implode("\0", [
            $driver === 'sqlite' ? 'v5' : 'v4',
            $this->cacheDependencyFingerprint(),
            $this->name,
            $driver,
            $this->getDatabaseName(),
            $this->tablePrefix,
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
        $schema = $this->config->get('schema');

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

    private function resetCacheIdentityFingerprints(): void
    {
        $this->cacheDependencyFingerprintMemo = null;
        $this->cacheScopeFingerprintMemo = null;
        $this->cacheTableTagMemo = [];
    }
}
