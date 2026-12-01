<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Query\Concerns;

use Generator;
use Infocyph\ArrayKit\Collection\Collection;
use Infocyph\ArrayKit\Collection\LazyCollection;
use Infocyph\DBLayer\Exceptions\QueryException;
use Infocyph\DBLayer\Pagination\SimplePaginator;

trait QueryBuilderResults
{
    /**
     * Execute an aggregate on a cloned builder without mutating this query.
     * @throws QueryException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function aggregate(string $function, string $column = '*'): mixed
    {
        $function = trim($function);
        if ($function === '') {
            throw QueryException::invalidParameter('function', 'Aggregate function must not be empty.');
        }

        return $this->runAggregate($function, $column, false);
    }

    /**
     * Materialize this result as ArrayKit's Collection.
     *
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function collect(): Collection
    {
        return new Collection($this->get());
    }

    /**
     * Iterate over rows lazily using the underlying PDO cursor.
     *
     * @return Generator<mixed>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function cursor(?int $fetchMode = null): Generator
    {
        return $this->stream($fetchMode);
    }

    /**
     * Execute the query and get all results.
     *
     * @return list<array<string,mixed>>
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function get(): array
    {
        $compiled = $this->executor->compileSelect($this);

        if (!$this->canUseResultCache()) {
            return $this->executor->selectCompiled($compiled);
        }

        $sql = $compiled->sql;
        $bindings = $compiled->bindings;
        $bindingFingerprint = $this->cacheBindingFingerprint($bindings);

        if ($bindingFingerprint === null) {
            return $this->executor->selectCompiled($compiled);
        }

        $cacheStartedAt = null;
        if ($this->connection->hasActiveQueryBudget()) {
            $cacheStartedAt = microtime(true);
            $this->connection->assertQueryCheckpoint($cacheStartedAt);
        }

        $result = $this->connection->queryCache()->remember(
            $this->resultCacheKey($sql, $bindingFingerprint),
            fn(): array => $this->executor->selectCompiled($compiled),
            $this->cacheTtl,
            $this->resultCacheTags(),
        );

        if ($cacheStartedAt !== null) {
            $this->connection->assertQueryCheckpoint($cacheStartedAt);
        }

        return $this->normalizeCachedRows($result);
    }

    /**
     * Iterate in bounded keyset batches, releasing the statement between batches.
     *
     * @return Generator<array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function lazyById(
        int $chunkSize = 1000,
        string $column = 'id',
        mixed $fromId = null,
        string $direction = 'asc',
    ): Generator {
        return $this->lazyByIdGenerator(
            $chunkSize,
            $column,
            $fromId,
            $direction,
            $this->connection->runwireBinding(),
        );
    }

    /**
     * Adapt bounded keyset iteration to ArrayKit's lazy transformation API.
     *
     * @return LazyCollection<non-negative-int, array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function lazyCollection(
        int $chunkSize = 1000,
        string $column = 'id',
        mixed $fromId = null,
        string $direction = 'asc',
    ): LazyCollection {
        $runwireBinding = $this->connection->runwireBinding();
        $collection = LazyCollection::fromFactory(
            function () use ($chunkSize, $column, $fromId, $direction, $runwireBinding): Generator {
                $index = 0;
                $builder = $this->cloneBuilder()->withoutCache();

                foreach ($builder->lazyByIdGenerator(
                    $chunkSize,
                    $column,
                    $fromId,
                    $direction,
                    $runwireBinding,
                ) as $row) {
                    yield $index++ => $row;
                }
            },
        );

        if ($runwireBinding === null) {
            return $collection;
        }

        return $collection->withRunwire(
            $runwireBinding['runtime'],
            $runwireBinding['request'],
            $runwireBinding['scope'],
        );
    }

    /**
     * Pluck a single column's values from the result set.
     *
     * @return array<int|string,mixed>
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function pluck(string $column, ?string $key = null): array
    {
        $results = $this->get();
        $values = [];
        $columnLabel = $this->qualifiedResultLabel($column);
        $keyLabel = $key === null ? null : $this->qualifiedResultLabel($key);

        foreach ($results as $row) {
            $value = \array_key_exists($column, $row) ? $row[$column] : ($row[$columnLabel] ?? null);

            if ($key === null) {
                $values[] = $value;

                continue;
            }

            $resolvedKey = \array_key_exists($key, $row) ? $row[$key] : ($row[$keyLabel ?? $key] ?? null);
            if (!is_int($resolvedKey) && !is_string($resolvedKey)) {
                continue;
            }

            $values[$resolvedKey] = $value;
        }

        return $values;
    }

    /**
     * Paginate without a COUNT query.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function simplePaginate(int $perPage = 15, ?int $page = null): SimplePaginator
    {
        if ($perPage <= 0) {
            throw QueryException::invalidLimit($perPage);
        }

        $page = max(1, $page ?? 1);
        $clone = $this->cloneBuilder();
        $clone->aggregate = null;
        $clone->offset = ($page - 1) * $perPage;
        $clone->limit = $perPage + 1;
        [$items, $hasMore] = $this->resolvePaginatedItems($clone->get(), $perPage);

        return new SimplePaginator($items, $perPage, $page, $hasMore);
    }

    /**
     * @phpstan-assert list<array<string,mixed>> $result
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    private function assertCachedRows(mixed $result): void
    {
        if (!is_array($result) || !array_is_list($result)) {
            throw QueryException::invalidParameter('cache', 'Cached query result must be a row list.');
        }

        foreach ($result as $row) {
            if (!is_array($row)) {
                throw QueryException::invalidParameter('cache', 'Cached query rows must be arrays.');
            }

            foreach (array_keys($row) as $key) {
                if (!is_string($key)) {
                    throw QueryException::invalidParameter('cache', 'Cached query row keys must be strings.');
                }
            }
        }
    }

    /**
     * @param array{
     *   runtime:\Infocyph\Runwire\RuntimeContext,
     *   request:?\Infocyph\Runwire\RequestContext,
     *   scope:?\Infocyph\Runwire\Coroutine\CoroutineScope
     * }|null $runwireBinding
     * @return Generator<array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function lazyByIdGenerator(
        int $chunkSize,
        string $column,
        mixed $fromId,
        string $direction,
        ?array $runwireBinding,
    ): Generator {
        $startedAt = microtime(true);

        foreach ($this->keysetChunks(
            $chunkSize,
            $column,
            $fromId,
            $direction,
            $runwireBinding,
        ) as [$rows]) {
            foreach ($rows as $row) {
                $this->connection->runWithRunwireBinding(
                    $runwireBinding,
                    function () use ($startedAt): void {
                        $this->connection->assertQueryCheckpoint($startedAt);
                    },
                );

                yield $row;
            }
        }
    }

    /**
     * @return list<array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    private function normalizeCachedRows(mixed $result): array
    {
        $this->assertCachedRows($result);

        return $result;
    }

    /**
     * Resolve PDO's unqualified output label only for an unambiguous single source.
     * Joined or computed projections must use explicit output aliases.
     */
    private function qualifiedResultLabel(string $column): string
    {
        $source = $this->fromAlias ?? $this->from;
        $separator = strrpos($column, '.');
        if (
            $source === null
            || $separator === false
            || $this->joins !== []
            || $this->unions !== []
            || substr($column, 0, $separator) !== $source
        ) {
            return $column;
        }

        $label = substr($column, $separator + 1);
        if ($this->columns === ['*'] || $this->columns === [$source . '.*']) {
            return $label;
        }

        foreach ($this->columns as $selected) {
            if (!is_string($selected) || preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/D', $selected) !== 1) {
                return $column;
            }
        }

        return in_array($column, $this->columns, true) || in_array($label, $this->columns, true) ? $label : $column;
    }
}
