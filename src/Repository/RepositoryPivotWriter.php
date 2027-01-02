<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Repository;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\RecordNotFoundException;
use Infocyph\DBLayer\Query\QueryBuilder;
use Infocyph\DBLayer\Query\Repository;
use InvalidArgumentException;

/** @internal */
final readonly class RepositoryPivotWriter
{
    private const int MAX_SYNC_ROWS = 500;

    /**
     * @param class-string<TableRepository> $related
     */
    public function __construct(
        private Connection $connection,
        private RelationDefinition $definition,
        private string $related,
        private string $parentTable,
        private string $parentKey,
        private string $relatedKey,
    ) {}

    /**
     * @param array<int|string,array<string,mixed>> $requested Related IDs mapped to their pivot attributes.
     * @return array{attached:int,detached:int,updated:int}
     * @throws \Throwable
     */
    public function mutate(Repository $parentRepository, int|string $parent, array $requested, string $operation): array
    {
        if (count($requested) > self::MAX_SYNC_ROWS || $this->related::connection() !== $this->connection) {
            throw new InvalidArgumentException('Pivot writes require one connection and bounded related IDs.');
        }
        $filters = $this->definition->pivotIdentity();
        if (isset($filters[$this->parentKey]) || isset($filters[$this->relatedKey])) {
            throw new InvalidArgumentException('Pivot endpoint keys cannot also be declared as fixed filters.');
        }
        $tenant = $parentRepository->tenantConstraint();
        if (array_intersect_key($filters, $tenant) !== $tenant) {
            throw new InvalidArgumentException('Tenant-scoped pivot writes require the same fixed pivot tenant.');
        }
        $this->assertAttributes($requested, $filters);

        $counts = ['attached' => 0, 'detached' => 0, 'updated' => 0];
        $this->connection->transaction(function () use ($parentRepository, $parent, $requested, $operation, $filters, $tenant, &$counts): void {
            $parentKey = RepositorySupport::column($this->definition->parentKey);
            $lockedParent = $parentRepository->builder()->select($parentKey)->where($parentKey, '=', $parent);
            if ($lockedParent->getComponents()['from'] !== $this->parentTable) {
                throw new InvalidArgumentException('Pivot parent scopes cannot change the endpoint table.');
            }
            $this->lock($lockedParent)->first() ?? throw RecordNotFoundException::forRepository($parentRepository::class);

            $pivot = $this->definition->pivotQuery($this->connection)->where(RepositorySupport::column($this->parentKey), '=', $parent);
            $current = $operation === 'sync' ? $this->currentLinks($pivot) : [];
            $this->assertVisibleRelated(array_keys($requested + $current), $tenant);

            $counts = $this->write($pivot, $filters + [$this->parentKey => $parent], $requested, $current, $operation);
        });

        return $counts;
    }

    /**
     * @param array<int|string,array<string,mixed>> $requested
     * @param array<string,mixed> $filters
     * @throws InvalidArgumentException
     */
    private function assertAttributes(array $requested, array $filters): void
    {
        $reserved = $filters + array_fill_keys([$this->parentKey, $this->relatedKey], true);
        $allowed = array_diff_key(array_fill_keys($this->definition->pivotColumns, true), $reserved);
        foreach ($requested as $attributes) {
            if (array_diff_key($attributes, $allowed) !== []) {
                throw new InvalidArgumentException('Pivot attributes must be declared writable projection columns.');
            }
        }
    }

    /**
     * @param list<int|string> $ids
     * @param array<string,int|string> $tenant
     * @throws \Throwable
     */
    private function assertVisibleRelated(array $ids, array $tenant): void
    {
        if ($ids === []) {
            return;
        }

        $query = $this->related::query();
        $this->definition->applyScopes($query);
        $query->apply(static function (QueryBuilder $builder) use ($tenant): void {
            foreach ($tenant as $column => $value) {
                $builder->where(RepositorySupport::column($column), '=', $value);
            }
        });
        $base = $this->lock($query->raw());
        if ($base->getComponents()['from'] !== $this->related::definition()->table) {
            throw new InvalidArgumentException('Pivot related scopes cannot change the endpoint table.');
        }
        $key = $this->definition->relatedKey;
        $visible = [];
        $size = $this->connection->safeBatchSize(fixedBindings: count($base->getBindings()), requested: self::MAX_SYNC_ROWS);
        foreach (array_chunk($ids, $size) as $batch) {
            $batchQuery = clone $base;
            foreach ($batchQuery->select($key)->whereIn($key, $batch)->get() as $row) {
                $id = $row[$key] ?? null;
                if (is_int($id) || is_string($id)) {
                    $visible[$id] = true;
                }
            }
        }
        if (array_diff_key(array_fill_keys($ids, true), $visible) !== []) {
            throw RecordNotFoundException::forRepository($this->related);
        }
    }

    /**
     * @return array<int|string,int|string>
     * @throws \Throwable
     */
    private function currentLinks(QueryBuilder $pivot): array
    {
        $rows = (clone $pivot)->select($this->relatedKey)->orderBy($this->relatedKey)->limit(self::MAX_SYNC_ROWS + 1)->get();
        if (count($rows) > self::MAX_SYNC_ROWS) {
            throw new InvalidArgumentException('Pivot synchronization exceeds the current-link limit.');
        }
        $current = [];
        foreach ($rows as $row) {
            $id = $row[$this->relatedKey] ?? null;
            if ((!is_int($id) && !is_string($id)) || isset($current[$id])) {
                throw new InvalidArgumentException('Pivot synchronization requires distinct integer or string related keys.');
            }
            $current[$id] = $id;
        }

        return $current;
    }

    /** @throws \Throwable */
    private function lock(QueryBuilder $query): QueryBuilder
    {
        return $this->connection->getDriverName() === 'sqlite' ? $query : $query->lockForUpdate();
    }

    /**
     * @param array<string,mixed> $identity
     * @param array<int|string,array<string,mixed>> $requested
     * @param array<int|string,int|string> $current
     * @return array{attached:int,detached:int,updated:int}
     * @throws \Throwable
     */
    private function write(QueryBuilder $pivot, array $identity, array $requested, array $current, string $operation): array
    {
        $counts = ['attached' => 0, 'detached' => 0, 'updated' => 0];
        foreach ($requested as $id => $values) {
            $row = (clone $pivot)->where(RepositorySupport::column($this->relatedKey), '=', $id);
            if ($operation === 'detach') {
                $counts['detached'] += $row->delete();
            } elseif ($operation === 'update' || isset($current[$id])) {
                if ($values !== []) {
                    $counts['updated'] += $row->update($values);
                }
            } else {
                $link = $identity + [$this->relatedKey => $id];
                $counts['attached'] += (int) $pivot->insertIfAbsent($link + $values, array_keys($link));
            }
        }

        $removed = array_values(array_diff_key($current, $requested));
        if ($removed !== []) {
            $counts['detached'] += $pivot->whereIn($this->relatedKey, $removed)->delete();
        }

        return $counts;
    }
}
