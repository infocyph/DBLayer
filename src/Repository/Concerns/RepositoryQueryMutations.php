<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Repository\Concerns;

use Infocyph\DBLayer\Query\QueryBuilder;
use Infocyph\DBLayer\Repository\TableQueryRepository;
use InvalidArgumentException;
use LogicException;

/**
 * Repository-aware fluent mutation terminals.
 *
 * Any QueryBuilder mutation without a repository-semantic equivalent is
 * intentionally blocked by RepositoryQuery and remains available through
 * raw()/builder() as an explicit policy bypass.
 */
trait RepositoryQueryMutations
{
    /**
     * @param list<array<string,mixed>> $rows
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function bulkInsert(array $rows): bool
    {
        return $this->insertRepository()->bulkInsert($rows);
    }

    /**
     * @param array<string,mixed> $attributes
     * @return array<string,mixed>
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function create(array $attributes): array
    {
        return $this->insertRepository()->create($attributes);
    }

    /**
     * Delete rows matching the current repository-aware fluent query.
     *
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException|\Infocyph\Runwire\Exception\CancelledException|\Throwable
     */
    public function delete(): int
    {
        return $this->tableRepository()->deleteWhere($this->writeScope());
    }

    /**
     * @param mixed $id Repository primary-key value.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function deleteById(mixed $id): int
    {
        return $this->scopedMutationRepository()->deleteById($id);
    }

    /**
     * @param array<string,mixed> $attributes
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function firstOrCreate(array $attributes, array $values = []): array
    {
        return $this->scopedMutationRepository()->firstOrCreate($attributes, $values);
    }

    /**
     * Permanently delete rows matching the current fluent query.
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function forceDelete(): int
    {
        return $this->tableRepository()->forceDeleteWhere($this->writeScope());
    }

    /**
     * @param mixed $id Repository primary-key value.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function forceDeleteById(mixed $id): int
    {
        return $this->scopedMutationRepository()->forceDeleteById($id);
    }

    /**
     * Insert one or many rows through repository write policy.
     *
     * @param array<string,mixed>|list<array<string,mixed>> $values
     * @throws \InvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function insert(array $values): bool
    {
        if ($values === []) {
            return true;
        }

        if (array_is_list($values)) {
            foreach ($values as $row) {
                if (!is_array($row)) {
                    throw new InvalidArgumentException('Repository bulk inserts require row arrays.');
                }
            }

            /** @var list<array<string,mixed>> $values */
            return $this->insertRepository()->bulkInsert($values);
        }

        /** @var array<string,mixed> $values */
        $this->insertRepository()->create($values);

        return true;
    }

    /**
     * Insert one row and return the repository primary/generated identifier.
     *
     * @param array<string,mixed> $values
     * @param ?string $sequence Identifier column override.
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function insertGetId(array $values, ?string $sequence = null): string
    {
        if ($values === []) {
            throw new InvalidArgumentException('Repository insertGetId requires one associative row.');
        }

        $row = $this->insertRepository()->create($values);
        $column = $sequence ?? $this->definition->primaryKey;
        $id = $row[$column] ?? null;

        if (!is_int($id) && !is_string($id)) {
            throw new LogicException(sprintf(
                'Repository insert did not return identifier column [%s].',
                $column,
            ));
        }

        return (string) $id;
    }

    /**
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     * @throws \Throwable
     */
    public function insertReturning(array $values, ?string $column = null): array
    {
        return $this->insertRepository()->insertReturning($values, $column);
    }

    /**
     * Restrict this query to soft-deleted rows.
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public function onlyTrashed(): self
    {
        $this->tableRepository()->onlyTrashed();
        $this->rebuildBuilder();

        return $this;
    }

    /**
     * Restore soft-deleted rows matching the current fluent query.
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function restore(): int
    {
        return $this->tableRepository()->restoreWhere($this->writeScope());
    }

    /**
     * @param mixed $id Repository primary-key value.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function restoreById(mixed $id): int
    {
        return $this->scopedMutationRepository()->restoreById($id);
    }

    /**
     * Update rows matching the current repository-aware fluent query.
     *
     * @param array<string,mixed> $values
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function update(array $values): int
    {
        return $this->tableRepository()->updateWhere($values, $this->writeScope());
    }

    /**
     * @param mixed $id Repository primary-key value.
     * @param array<string,mixed> $values
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function updateById(mixed $id, array $values): int
    {
        return $this->scopedMutationRepository()->updateById($id, $values);
    }

    /**
     * @param mixed $id Repository primary-key value.
     * @param array<string,mixed> $values
     * @param int|float|string $expectedVersion Expected optimistic-lock value.
     * @param ?string $versionColumn Optimistic-lock column override.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function updateByIdWithVersion(
        mixed $id,
        array $values,
        int|float|string $expectedVersion,
        ?string $versionColumn = null,
    ): bool {
        return $this->scopedMutationRepository()->updateByIdWithVersion($id, $values, $expectedVersion, $versionColumn);
    }

    /**
     * @param array<string,mixed> $attributes
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function updateOrCreate(array $attributes, array $values = []): array
    {
        return $this->scopedMutationRepository()->updateOrCreate($attributes, $values);
    }

    /**
     * Upsert one or many rows through repository write policy.
     *
     * @param array<string,mixed>|list<array<string,mixed>> $values
     * @param list<string> $uniqueBy
     * @param list<string>|null $update
     * @throws \InvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function upsert(array $values, array $uniqueBy, ?array $update = null): bool
    {
        return $this->insertRepository()->upsert($values, $uniqueBy, $update);
    }

    /**
     * Restore default soft-delete visibility for this query.
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public function withoutTrashed(): self
    {
        $this->tableRepository()->withoutTrashed();
        $this->rebuildBuilder();

        return $this;
    }

    /**
     * Include soft-deleted rows for this query only.
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public function withTrashed(): self
    {
        $this->tableRepository()->withTrashed();
        $this->rebuildBuilder();

        return $this;
    }

    /** @throws LogicException */
    private function insertRepository(): TableQueryRepository
    {
        if ($this->operations !== [] || $this->queryScopes !== []) {
            throw new LogicException('Repository inserts and upserts cannot apply fluent constraints.');
        }

        return $this->tableRepository();
    }

    private function isBlockedBuilderMutation(string $method): bool
    {
        return in_array(strtolower($method), [
            'insertifabsent',
            'insertignore',
            'truncate',
            'upsertreturning',
        ], true);
    }

    /** @throws \LogicException */
    private function scopedMutationRepository(): TableQueryRepository
    {
        $repository = $this->tableRepository();
        if ($this->operations === [] && $this->queryScopes === []) {
            return $repository;
        }

        return (clone $repository)->addGlobalScope($this->writeScope());
    }

    /**
     * @throws \LogicException
     */
    private function tableRepository(): TableQueryRepository
    {
        if (!$this->repository instanceof TableQueryRepository) {
            throw new LogicException('Repository-aware mutation requires TableQueryRepository.');
        }

        return $this->repository;
    }

    /**
     * @return callable(QueryBuilder):void
     */
    private function writeScope(): callable
    {
        $scope = $this->scope();

        return static function (QueryBuilder $query) use ($scope): void {
            $before = $query->getComponents();
            $scope($query);
            $after = $query->getComponents();
            if ($after['from'] !== $before['from'] || $after['fromAlias'] !== $before['fromAlias']) {
                throw new LogicException('Repository write scopes cannot change the mutation source.');
            }
        };
    }
}
