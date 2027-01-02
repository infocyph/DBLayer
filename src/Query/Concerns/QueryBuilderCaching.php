<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Query\Concerns;

use DateInterval;
use Infocyph\DBLayer\Exceptions\QueryException;
use Infocyph\DBLayer\Query\Core\CompiledQuery;
use Infocyph\DBLayer\Query\Core\QueryPayload;
use Infocyph\DBLayer\Query\Core\UncacheableQueryResult;
use PDO;

trait QueryBuilderCaching
{
    private bool $cacheEnabled = false;

    private ?string $cacheKey = null;

    /** @var list<string> */
    private array $cacheTags = [];

    private DateInterval|int|null $cacheTtl = null;

    private bool $hasExplicitCacheTags = false;

    /**
     * Opt this query into CacheLayer-backed result caching.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    public function cacheFor(DateInterval|int|null $ttl): self
    {
        if (is_int($ttl) && $ttl < 1) {
            throw QueryException::invalidParameter('cacheFor', 'TTL must be a positive integer or null.');
        }

        $this->cacheEnabled = true;
        $this->cacheTtl = $ttl;

        return $this;
    }

    /**
     * Set an optional explicit identity for this cached query.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    public function cacheKey(?string $key): self
    {
        $key = $key === null ? null : trim($key);

        if ($key === '') {
            throw QueryException::invalidParameter('cacheKey', 'Cache key must not be empty.');
        }

        $this->cacheKey = $key;

        return $this;
    }

    /**
     * Add explicit CacheLayer tags to this query.
     *
     * @param array<string>|string ...$tags
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    public function cacheTags(array|string ...$tags): self
    {
        foreach ($tags as $tagGroup) {
            foreach ((array) $tagGroup as $tag) {
                $this->cacheTags[] = self::validateCallerCacheTag($tag);
            }
        }

        $this->cacheTags = array_values(array_unique($this->cacheTags));
        sort($this->cacheTags, SORT_STRING);
        $this->hasExplicitCacheTags = $this->cacheTags !== [];

        return $this;
    }

    /**
     * Disable result caching on this builder and its clones.
     */
    public function withoutCache(): self
    {
        $this->cacheEnabled = false;

        return $this;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    private static function validateCallerCacheTag(string $tag): string
    {
        $tag = trim($tag);

        if ($tag === '' || strlen($tag) > 64 || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/', $tag) !== 1) {
            throw QueryException::invalidParameter(
                'cacheTags',
                'Cache tags must be 1-64 characters from [A-Za-z0-9_.-] and start with alphanumeric.',
            );
        }

        return $tag;
    }

    /**
     * @return list<string>
     *
     * @throws \LogicException
     */
    private function automaticTableTags(): array
    {
        return array_map(
            fn(string $table): string => $this->connection->cacheTableTag($table),
            $this->dependencyTables($this->toPayload()),
        );
    }

    /** @param list<mixed> $bindings */
    private function cacheBindingFingerprint(array $bindings): ?string
    {
        $encoded = [];

        foreach ($bindings as $binding) {
            if ($binding instanceof \Stringable) {
                $binding = (string) $binding;
            }

            $value = match (true) {
                $binding === null => 'n',
                is_bool($binding) => 'b:' . (int) $binding,
                is_int($binding) => 'i:' . $binding,
                is_float($binding) => 'f:' . sprintf('%.17g', $binding),
                is_string($binding) => 's:' . strlen($binding) . ':' . $binding,
                default => null,
            };

            if ($value === null) {
                return null;
            }

            $encoded[] = $value;
        }

        return hash('sha3-256', implode("\0", $encoded), true);
    }

    /**
     * @throws \Throwable
     */
    private function canUseResultCache(CompiledQuery $compiled): bool
    {
        if (
            !$this->cacheEnabled
            || $compiled->lockingRead
            || $this->connection->isPretending()
            || $this->connection->getFetchMode() !== PDO::FETCH_ASSOC
            || $this->connection->managedTransactionLevel() > 0
            || $this->connection->hasActiveNativeTransaction()
        ) {
            return false;
        }

        if ($this->connection->hasStickyWrite()) {
            return false;
        }

        if (($this->containsRawFragments || $this->foreignCacheDependency) && !$this->hasExplicitCacheTags) {
            return false;
        }

        return $this->connection->allowsResultCache($compiled->readPosition);
    }

    /**
     * @param array<string,true> $visibleCtes
     * @return list<string>
     */
    private function dependencyTables(QueryPayload $payload, array $visibleCtes = []): array
    {
        $tables = [];
        foreach ($payload->ctes as $cte) {
            if ($cte['recursive']) {
                $visibleCtes[$cte['name']] = true;
            }
            if ($cte['query'] instanceof QueryPayload) {
                array_push($tables, ...$this->dependencyTables($cte['query'], $visibleCtes));
            }
            $visibleCtes[$cte['name']] = true;
        }

        return array_values(array_unique([...$tables, ...$this->sourceDependencies($payload, $visibleCtes)]));
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     */
    private function invalidateCachedTables(): void
    {
        if (!$this->connection->hasQueryCache()) {
            return;
        }

        $tags = $this->automaticTableTags();
        if ($tags === []) {
            return;
        }

        $this->connection->invalidateQueryCacheTagsAfterCommit($tags);
    }

    /**
     * @return list<array<string,mixed>>
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Throwable
     */
    private function rememberQueryRows(CompiledQuery $query, string $bindingFingerprint): array
    {
        $scope = $this->connection->cacheScopeFingerprint();
        $cache = $this->connection->queryCache();

        try {
            $result = $cache->remember(
                $this->resultCacheKey($query->sql, $bindingFingerprint, $scope),
                function () use ($query, $scope, $cache): array {
                    $rows = $this->executor->selectCompiled($query);
                    if ($this->connection->getFetchMode() !== PDO::FETCH_ASSOC || !$this->connection->hasQueryCache()
                        || $this->connection->queryCache() !== $cache || !$this->connection->allowsResultCache($query->readPosition)
                        || !hash_equals($scope, $this->connection->cacheScopeFingerprint())) {
                        // An execution observer can change the mode on a cache miss.
                        throw new UncacheableQueryResult($rows);
                    }

                    return $rows;
                },
                $this->cacheTtl,
                $this->resultCacheTags(),
            );
        } catch (UncacheableQueryResult $result) {
            return $result->rows;
        }

        $this->assertCachedRows($result);

        return $result;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    private function resultCacheKey(string $sql, string $bindingFingerprint, string $scope): string
    {
        $query = hash('sha3-256', 'select-assoc-v5:'
            . $scope
            . $bindingFingerprint
            . strlen($sql) . ':' . $sql
            . count($this->cacheTags) . ':' . implode("\0", $this->cacheTags) . "\0"
            . ($this->cacheKey ?? ''));

        return 'dblayer.query.' . substr($query, 0, 48);
    }

    /**
     * @return list<string>
     * @throws \LogicException
     */
    private function resultCacheTags(): array
    {
        return array_values(array_unique([
            ...$this->automaticTableTags(),
            ...$this->cacheTags,
        ]));
    }

    /**
     * @param array<string,true> $visibleCtes
     * @return list<string>
     */
    private function sourceDependencies(QueryPayload $payload, array $visibleCtes): array
    {
        $tables = $this->tableDependency($payload->table, $visibleCtes);
        if ($payload->sourceQuery !== null) {
            array_push($tables, ...$this->dependencyTables($payload->sourceQuery, $visibleCtes));
        }
        foreach ($payload->joins as $join) {
            $table = is_array($join) ? ($join['table'] ?? null) : null;
            array_push($tables, ...$this->tableDependency($table, $visibleCtes));
        }
        foreach ([...$payload->joins, ...$payload->unions, ...$payload->wheres, ...$payload->havings] as $entry) {
            $query = is_array($entry) ? ($entry['query'] ?? null) : null;
            if ($query instanceof QueryPayload) {
                array_push($tables, ...$this->dependencyTables($query, $visibleCtes));
            }
        }

        return $tables;
    }

    /**
     * @param array<string,true> $ctes
     * @return list<string>
     */
    private function tableDependency(mixed $table, array $ctes): array
    {
        return is_string($table) && !isset($ctes[$table]) && preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/D', $table) === 1
            ? [$table]
            : [];
    }
}
