<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Repository;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Driver\Support\TablePrefixMapper;
use Infocyph\DBLayer\Query\QueryBuilder;
use InvalidArgumentException;

/** Apply relation-existence constraints without loading relation graphs. */
final readonly class RepositoryRelationFilter
{
    /**
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private Connection $parentConnection,
        private int $batchSize = 500,
    ) {
        if ($batchSize < 1) {
            throw new InvalidArgumentException('Relation batch size must be at least one.');
        }
    }

    /**
     * @param null|callable(QueryBuilder):void $constraint
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     * @throws \Infocyph\Runwire\Exception\CancelledException
     */
    public function apply(
        RepositoryQuery $parentQuery,
        RelationDefinition $definition,
        ?callable $constraint = null,
        bool $not = false,
        ?string $nested = null,
    ): void {
        if ($nested !== null) {
            if ($definition->through !== null || $definition->oneOfManyAggregate !== null || !$this->canUseCorrelatedExists($definition)) {
                throw new InvalidArgumentException('Nested relation existence requires a direct relation on the same connection.');
            }
            $this->applyDirectExists($parentQuery, $definition, $constraint, $not, $nested);

            return;
        }
        if ($definition->oneOfManyAggregate !== null) {
            $matching = $this->matchingOneOfManyParentKeys($definition, $constraint);
            $this->applyValues(
                $parentQuery,
                $definition->parentKey,
                RepositorySupport::uniqueValues($matching),
                $not,
            );

            return;
        }
        if ($definition->through !== null) {
            $matching = new RepositoryThroughRelation($this->batchSize)
                ->matchingParentKeys($definition, $constraint);
            $this->applyValues($parentQuery, $definition->parentKey, $matching, $not);

            return;
        }
        if ($definition->type === RelationDefinition::MORPH_TO) {
            $this->applyMorphTo($parentQuery, $definition, $constraint, $not);

            return;
        }
        if ($definition->pivotTable !== null && $definition->related !== null && $definition->related::connection() === $this->parentConnection) {
            $this->applyPivotExists($parentQuery, $definition, $constraint, $not);

            return;
        }
        if ($this->canUseCorrelatedExists($definition)) {
            $this->applyDirectExists($parentQuery, $definition, $constraint, $not);

            return;
        }

        if ($definition->parentColumns !== []) {
            throw new InvalidArgumentException('Composite relation existence requires the same connection.');
        }
        $matching = match ($definition->type) {
            RelationDefinition::BELONGS_TO_MANY,
            RelationDefinition::MORPH_TO_MANY => $this->matchingPivotParentKeys($definition, $constraint),
            default => $this->matchingDirectParentKeys($definition, $constraint),
        };
        $this->applyValues($parentQuery, $definition->parentKey, $matching, $not);
    }

    /**
     * @param list<int|float|string|bool> $values
     * @param positive-int $batchSize
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    private static function applyChunkedIn(
        QueryBuilder $query,
        string $column,
        array $values,
        bool $not,
        int $batchSize,
        string $firstBoolean = 'and',
    ): void {
        $chunks = array_chunk($values, $batchSize);
        if ($chunks === []) {
            $query->whereIn($column, [], $firstBoolean, $not);

            return;
        }

        foreach ($chunks as $index => $chunk) {
            $boolean = $index === 0 ? $firstBoolean : ($not ? 'and' : 'or');
            $query->whereIn($column, $chunk, $boolean, $not);
        }
    }

    /**
     * @param non-empty-list<string> $parentKeys
     * @param non-empty-list<string> $relatedKeys
     * @throws \Throwable
     */
    private function applyCorrelatedExists(RepositoryQuery $parentQuery, QueryBuilder $relatedBuilder, array $parentKeys, array $relatedKeys, bool $not): void
    {
        $components = $parentQuery->raw()->getComponents();
        $parentSource = $components['from'] ?? null;
        if (!is_string($parentSource) || trim($parentSource) === '') {
            throw new InvalidArgumentException('Repository relation filters require a concrete parent table source.');
        }

        $parentAlias = $components['fromAlias'] ?? null;
        $outer = is_string($parentAlias) && $parentAlias !== ''
            ? $parentAlias
            : TablePrefixMapper::physicalTable($parentSource, $this->parentConnection->getTablePrefix());
        $parentQuery->apply(static function (QueryBuilder $parent) use ($relatedBuilder, $relatedKeys, $parentKeys, $outer, $not): void {
            $parent->whereExists(static function (QueryBuilder $exists) use ($relatedBuilder, $relatedKeys, $parentKeys, $outer): void {
                $alias = '__repo_relation';
                $exists->fromSub($relatedBuilder, $alias)->select($alias . '.' . $relatedKeys[0]);
                foreach (array_combine($relatedKeys, $parentKeys) as $relatedKey => $parentKey) {
                    $exists->whereColumn($alias . '.' . $relatedKey, '=', $outer . '.' . $parentKey);
                }
            }, not: $not);
        });
    }

    /**
     * @param null|callable(QueryBuilder):void $constraint
     *
     * @throws \InvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException|\Infocyph\DBLayer\Exceptions\SecurityException|\Throwable|\Infocyph\Runwire\Exception\CancelledException
     */
    private function applyDirectExists(
        RepositoryQuery $parentQuery,
        RelationDefinition $definition,
        ?callable $constraint,
        bool $not,
        ?string $nested = null,
    ): void {
        $related = $definition->related
            ?? throw new InvalidArgumentException('Direct relation requires a related repository.');
        $relatedQuery = $this->relatedQuery($related, $definition, $nested === null ? $constraint : null);
        if ($nested !== null) {
            $relatedQuery->whereHas($nested, $constraint);
        }
        $relatedBuilder = $relatedQuery->raw();
        $parentKeys = $definition->parentColumns === [] ? [$definition->parentKey] : $definition->parentColumns;
        $relatedKeys = $definition->relatedColumns === [] ? [$definition->relatedKey] : $definition->relatedColumns;

        $this->applyCorrelatedExists($parentQuery, $relatedBuilder, $parentKeys, $relatedKeys, $not);
    }

    /**
     * @param null|callable(QueryBuilder):void $constraint
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function applyMorphTo(
        RepositoryQuery $parentQuery,
        RelationDefinition $definition,
        ?callable $constraint,
        bool $not,
    ): void {
        $typeColumn = RepositorySupport::column($definition->morphTypeColumn
            ?? throw new InvalidArgumentException('Morph-to relation requires a type column.'));
        $idColumn = RepositorySupport::column($definition->morphIdColumn
            ?? throw new InvalidArgumentException('Morph-to relation requires an id column.'));
        $groups = $this->morphGroups($definition, $constraint);
        $batchSize = max(1, $this->parentConnection->safeBatchSize(requested: $this->batchSize));

        if ($not) {
            $parentQuery->apply(function (QueryBuilder $query) use ($groups, $typeColumn, $idColumn, $batchSize): void {
                foreach ($groups as $alias => $ids) {
                    $this->applyNegatedMorphGroup($query, $typeColumn, $idColumn, $alias, $ids, $batchSize);
                }
            });

            return;
        }

        $parentQuery->apply(function (QueryBuilder $query) use ($groups, $typeColumn, $idColumn, $batchSize): void {
            $this->applyPositiveMorphGroups($query, $groups, $typeColumn, $idColumn, $batchSize);
        });
    }

    /**
     * @param list<int|float|string|bool> $ids
     * @param positive-int $batchSize
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    private function applyNegatedMorphGroup(
        QueryBuilder $query,
        string $typeColumn,
        string $idColumn,
        string $alias,
        array $ids,
        int $batchSize,
    ): void {
        if ($ids === []) {
            return;
        }

        $query->where(static function (QueryBuilder $nested) use ($typeColumn, $idColumn, $alias, $ids, $batchSize): void {
            $nested->where(RepositorySupport::column($typeColumn), '!=', $alias);
            self::applyChunkedIn($nested, $idColumn, $ids, true, $batchSize, 'or');
        });
    }

    /**
     * @param null|callable(QueryBuilder):void $constraint
     * @throws \Throwable
     */
    private function applyPivotExists(RepositoryQuery $parent, RelationDefinition $definition, ?callable $constraint, bool $not): void
    {
        $related = $definition->related ?? throw new InvalidArgumentException('Pivot relation requires a related repository.');
        $parentKey = $definition->pivotParentKey ?? throw new InvalidArgumentException('Pivot relation requires a parent key.');
        $relatedKey = $definition->pivotRelatedKey ?? throw new InvalidArgumentException('Pivot relation requires a related key.');
        $relatedQuery = $this->relatedQuery($related, $definition, $constraint)->raw()->select($definition->relatedKey);
        $pivot = $definition->pivotQuery($this->parentConnection)->select($parentKey)->whereIn($relatedKey, $relatedQuery);
        $this->applyCorrelatedExists($parent, $pivot, [$definition->parentKey], [$parentKey], $not);
    }

    /**
     * @param array<string,list<int|float|string|bool>> $groups
     * @param positive-int $batchSize
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    private function applyPositiveMorphGroups(
        QueryBuilder $query,
        array $groups,
        string $typeColumn,
        string $idColumn,
        int $batchSize,
    ): void {
        $query->where(static function (QueryBuilder $nested) use ($groups, $typeColumn, $idColumn, $batchSize): void {
            $first = true;
            foreach ($groups as $alias => $ids) {
                if ($ids === []) {
                    continue;
                }
                $nested->where(static function (QueryBuilder $group) use ($typeColumn, $idColumn, $alias, $ids, $batchSize): void {
                    $group->where(RepositorySupport::column($typeColumn), '=', $alias);
                    self::applyChunkedIn($group, $idColumn, $ids, false, $batchSize);
                }, boolean: $first ? 'and' : 'or');
                $first = false;
            }
            if ($first) {
                $nested->whereIn($idColumn, []);
            }
        });
    }

    /**
     * @param list<int|float|string|bool> $values
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     */
    private function applyValues(
        RepositoryQuery $query,
        string $column,
        array $values,
        bool $not,
    ): void {
        $column = RepositorySupport::column($column);
        $batchSize = max(1, $this->parentConnection->safeBatchSize(requested: $this->batchSize));
        $query->apply(function (QueryBuilder $builder) use ($column, $values, $not, $batchSize): void {
            $capacity = $this->parentConnection->safeBatchSize(fixedBindings: count($builder->getBindings()));
            if (count($values) > $capacity) {
                throw new InvalidArgumentException('Relation filter exceeds the available parameter budget.');
            }
            self::applyChunkedIn($builder, $column, $values, $not, $batchSize);
        });
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    private function canUseCorrelatedExists(RelationDefinition $definition): bool
    {
        if (in_array($definition->type, [
            RelationDefinition::BELONGS_TO_MANY,
            RelationDefinition::MORPH_TO,
            RelationDefinition::MORPH_TO_MANY,
        ], true)) {
            return false;
        }
        $related = $definition->related;

        return $related !== null && $related::connection() === $this->parentConnection;
    }

    /**
     * @return list<int|float|string|bool>
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function distinctColumnValues(RepositoryQuery $query, string $column): array
    {
        $column = RepositorySupport::column($column);
        $values = [];
        foreach ($query->raw()->select($column)->distinct()->cursor() as $candidateRow) {
            $row = RepositorySupport::row($candidateRow);
            if ($row !== null && ($row[$column] ?? null) !== null) {
                $values[] = $row[$column];
            }
        }

        return RepositorySupport::uniqueValues($values);
    }

    /**
     * @param null|callable(QueryBuilder):void $constraint
     * @return list<int|float|string|bool>
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function matchingDirectParentKeys(RelationDefinition $definition, ?callable $constraint): array
    {
        $related = $definition->related
            ?? throw new InvalidArgumentException('Direct relation requires a related repository.');

        return $this->distinctColumnValues(
            $this->relatedQuery($related, $definition, $constraint),
            $definition->relatedKey,
        );
    }

    /**
     * @param null|callable(QueryBuilder):void $constraint
     * @return list<mixed>
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function matchingOneOfManyParentKeys(
        RelationDefinition $definition,
        ?callable $constraint,
    ): array {
        $related = $definition->related
            ?? throw new InvalidArgumentException('One-of-many relation requires a related repository.');
        $primaryKey = $related::definition()->primaryKey;
        $winners = new RepositoryOneOfManySelector($this->batchSize)->select($definition);

        if ($winners === []) {
            return [];
        }

        if ($constraint === null) {
            return array_values(array_map(
                static fn(array $winner): mixed => $winner['parent'],
                $winners,
            ));
        }

        $parentById = [];
        foreach ($winners as $winner) {
            $parentById[RepositorySupport::key($winner['id'])] = $winner['parent'];
        }

        $ids = array_values(array_map(
            static fn(array $winner): mixed => $winner['id'],
            $winners,
        ));
        $batchSize = $related::connection()->safeBatchSize(requested: $this->batchSize);
        $matches = [];

        foreach (array_chunk($ids, $batchSize) as $chunk) {
            $query = $related::query()->apply(
                static function (QueryBuilder $builder) use ($primaryKey, $chunk): void {
                    $builder->whereIn($primaryKey, $chunk);
                },
            );
            $query->apply($constraint);

            foreach ($query->raw()->select($primaryKey)->cursor() as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $parent = $parentById[RepositorySupport::key($row[$primaryKey] ?? null)] ?? null;
                if ($parent === null) {
                    continue;
                }

                $matches[RepositorySupport::key($parent)] = $parent;
            }
        }

        return array_values($matches);
    }

    /**
     * @param null|callable(QueryBuilder):void $constraint
     * @return list<int|float|string|bool>
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function matchingPivotParentKeys(RelationDefinition $definition, ?callable $constraint): array
    {
        $pivotParentKey = RepositorySupport::column($definition->pivotParentKey
            ?? throw new InvalidArgumentException('Many-to-many relation requires a pivot parent key.'));
        $pivotRelatedKey = RepositorySupport::column($definition->pivotRelatedKey
            ?? throw new InvalidArgumentException('Many-to-many relation requires a pivot related key.'));
        $related = $definition->related
            ?? throw new InvalidArgumentException('Many-to-many relation requires a related repository.');
        $relatedQuery = $related::query();
        $definition->applyScopes($relatedQuery, $constraint);
        $relatedIds = $this->distinctColumnValues($relatedQuery, $definition->relatedKey);
        if ($relatedIds === []) {
            return [];
        }

        $values = [];
        $batchSize = max(1, $this->parentConnection->safeBatchSize(requested: $this->batchSize));
        foreach (array_chunk($relatedIds, $batchSize) as $chunk) {
            $query = $definition->pivotQuery($this->parentConnection)
                ->select($pivotParentKey)
                ->whereIn($pivotRelatedKey, $chunk);
            foreach ($query->get() as $candidateRow) {
                $row = RepositorySupport::row($candidateRow);
                if ($row !== null && ($row[$pivotParentKey] ?? null) !== null) {
                    $values[] = $row[$pivotParentKey];
                }
            }
        }

        return RepositorySupport::uniqueValues($values);
    }

    /**
     * @param null|callable(QueryBuilder):void $constraint
     * @return array<string,list<int|float|string|bool>>
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function morphGroups(RelationDefinition $definition, ?callable $constraint): array
    {
        $groups = [];
        foreach ($definition->morphMap as $alias => $related) {
            $query = $related::query();
            $definition->applyScopes($query, $constraint);
            $groups[$alias] = $this->distinctColumnValues($query, $definition->relatedKey);
        }

        return $groups;
    }

    /**
     * @param class-string<TableRepository> $related
     * @param null|callable(QueryBuilder):void $constraint
     *
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Throwable
     */
    private function relatedQuery(
        string $related,
        RelationDefinition $definition,
        ?callable $constraint,
    ): RepositoryQuery {
        $query = $related::query();
        if (
            in_array($definition->type, [RelationDefinition::MORPH_ONE, RelationDefinition::MORPH_MANY], true)
            && $definition->morphTypeColumn !== null
            && $definition->morphAlias !== null
        ) {
            $column = RepositorySupport::column($definition->morphTypeColumn);
            $alias = $definition->morphAlias;
            $query->apply(static function (QueryBuilder $builder) use ($column, $alias): void {
                $builder->where($column, '=', $alias);
            });
        }
        $definition->applyScopes($query, $constraint);

        return $query;
    }
}
