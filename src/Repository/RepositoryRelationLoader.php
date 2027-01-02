<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Repository;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Query\QueryBuilder;
use InvalidArgumentException;

/**
 * Repository-aware bounded relation projection.
 *
 * Parent and pivot reads stay explicit while related rows are fetched through
 * the related TableRepository so its scopes, casts, cache policy, and other
 * repository read semantics remain intact.
 */
final readonly class RepositoryRelationLoader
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
     * @param list<array<string,mixed>> $parents
     * @param null|callable(QueryBuilder):void $constraint
     * @return list<array<string,mixed>>
     * @throws \InvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function load(
        array $parents,
        string $as,
        RelationDefinition $definition,
        ?callable $constraint = null,
    ): array {
        if ($parents === []) {
            return $parents;
        }

        if ($definition->parentColumns !== []) {
            return $this->loadComposite($parents, $as, $definition, $constraint);
        }

        if ($definition->through !== null) {
            return new RepositoryThroughRelation($this->batchSize)
                ->load($parents, $as, $definition, $constraint);
        }

        if ($definition->oneOfManyAggregate !== null) {
            return new RepositoryOneOfManyRelation($this->batchSize)
                ->load($parents, $as, $definition, $constraint);
        }

        return match ($definition->type) {
            RelationDefinition::BELONGS_TO,
            RelationDefinition::HAS_ONE,
            RelationDefinition::MORPH_ONE => $this->one($parents, $as, $definition, $constraint),
            RelationDefinition::HAS_MANY,
            RelationDefinition::MORPH_MANY => $this->many($parents, $as, $definition, $constraint),
            RelationDefinition::BELONGS_TO_MANY,
            RelationDefinition::MORPH_TO_MANY => $this->manyToMany($parents, $as, $definition, $constraint),
            RelationDefinition::MORPH_TO => $this->morphTo($parents, $as, $definition, $constraint),
            default => throw new InvalidArgumentException(sprintf(
                'Unsupported relation type [%s].',
                $definition->type,
            )),
        };
    }

    /**
     * @param list<int|float|string|bool> $values
     * @param null|callable(QueryBuilder):void $constraint
     * @return list<array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function fetchByValues(
        array $values,
        RelationDefinition $definition,
        ?callable $constraint,
    ): array {
        $related = $definition->related
            ?? throw new InvalidArgumentException('Relation does not have a single related repository class.');

        return $this->fetchForClass(
            $values,
            $related,
            $definition->relatedKey,
            $definition->columns,
            $definition->scope,
            $constraint,
            in_array($definition->type, [RelationDefinition::MORPH_ONE, RelationDefinition::MORPH_MANY], true)
                ? $definition->morphTypeColumn
                : null,
            in_array($definition->type, [RelationDefinition::MORPH_ONE, RelationDefinition::MORPH_MANY], true)
                ? $definition->morphAlias
                : null,
        );
    }

    /**
     * @param list<int|float|string|bool> $values
     * @param class-string<TableRepository> $related
     * @param list<string> $columns
     * @param null|callable(QueryBuilder):void $constraint
     * @return list<array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function fetchForClass(
        array $values,
        string $related,
        string $relatedKey,
        array $columns,
        mixed $scope,
        ?callable $constraint,
        ?string $morphTypeColumn = null,
        ?string $morphAlias = null,
    ): array {
        if ($values === []) {
            return [];
        }

        $relatedKey = RepositorySupport::column($relatedKey);
        $morphTypeColumn = $morphTypeColumn === null ? null : RepositorySupport::column($morphTypeColumn);
        $columns = RepositorySupport::projection($columns, $relatedKey)[0];
        $batchSize = max(1, $related::connection()->safeBatchSize(requested: $this->batchSize));
        $rows = [];

        foreach (array_chunk($values, $batchSize) as $chunk) {
            $query = $related::query()->apply(
                static function (QueryBuilder $builder) use ($relatedKey, $chunk, $morphTypeColumn, $morphAlias): void {
                    $builder->whereIn($relatedKey, $chunk);
                    if ($morphTypeColumn !== null && $morphAlias !== null) {
                        $builder->where($morphTypeColumn, '=', $morphAlias);
                    }
                },
            );

            if ($scope !== null) {
                /** @var callable(QueryBuilder):void $scope */
                $query->apply($scope);
            }
            if ($constraint !== null) {
                $query->apply($constraint);
            }

            array_push($rows, ...RepositorySupport::rows($query->get($columns)->toArray()));
        }

        return $rows;
    }

    /**
     * @param array<string,array<string,int|float|string|bool>> $groupedValues
     * @param null|callable(QueryBuilder):void $constraint
     * @return array<string,array<string,array<string,mixed>>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function fetchMorphRows(
        array $groupedValues,
        RelationDefinition $definition,
        ?callable $constraint,
    ): array {
        $indexed = [];

        foreach ($groupedValues as $type => $valuesByKey) {
            $related = $definition->morphMap[$type];
            $rows = $this->fetchForClass(
                array_values($valuesByKey),
                $related,
                $definition->relatedKey,
                $definition->columns,
                $definition->scope,
                $constraint,
            );

            foreach ($rows as $row) {
                $indexed[$type][RepositorySupport::key($row[$definition->relatedKey] ?? null)] = $row;
            }
        }

        return $indexed;
    }

    /**
     * @param list<array<string,mixed>> $parents
     * @param null|callable(QueryBuilder):void $constraint
     * @return list<array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function fetchRelated(
        array $parents,
        RelationDefinition $definition,
        ?callable $constraint,
    ): array {
        return $this->fetchByValues(
            RepositorySupport::uniqueValues(array_column($parents, $definition->parentKey)),
            $definition,
            $constraint,
        );
    }

    /**
     * @param list<array<string,mixed>> $parents
     * @return array<string,array<string,int|float|string|bool>>
     * @throws \InvalidArgumentException
     */
    private function groupMorphValues(
        array $parents,
        string $as,
        RelationDefinition $definition,
        string $typeColumn,
        string $idColumn,
    ): array {
        $grouped = [];

        foreach ($parents as $parent) {
            $type = $parent[$typeColumn] ?? null;
            $id = $parent[$idColumn] ?? null;
            if ($type === null || $id === null) {
                continue;
            }
            if (!is_string($type) || !array_key_exists($type, $definition->morphMap)) {
                throw new InvalidArgumentException(sprintf(
                    'Unmapped morph discriminator [%s] for relation [%s].',
                    is_scalar($type) ? (string) $type : get_debug_type($type),
                    $as,
                ));
            }

            $value = RepositorySupport::value($id);
            if ($value !== null) {
                $grouped[$type][RepositorySupport::key($value)] = $value;
            }
        }

        return $grouped;
    }

    /**
     * @param list<array<string,mixed>> $parents
     * @param null|callable(QueryBuilder):void $constraint
     * @return list<array<string,mixed>>
     * @throws \Throwable
     */
    private function loadComposite(array $parents, string $as, RelationDefinition $definition, ?callable $constraint): array
    {
        $related = $definition->related ?? throw new InvalidArgumentException('Composite relation requires a related repository.');
        $tuples = RepositorySupport::relatedTuples($parents, $definition->parentColumns, $definition->relatedColumns);
        [$columns, $extra] = RepositorySupport::projection($definition->columns, $definition->relatedColumns);
        $extra = array_fill_keys($extra, true);
        $query = $related::query();
        $definition->applyScopes($query, $constraint);
        $size = $related::connection()->safeBatchSize(
            count($definition->relatedColumns),
            count($query->raw()->getBindings()),
            min($this->batchSize, 250),
        );
        $matches = [];

        foreach (array_chunk($tuples, $size) as $chunk) {
            $slice = clone $query;
            $slice->apply(static fn(QueryBuilder $builder) => RepositorySupport::whereTuples($builder, $chunk));
            $scoped = $slice->get($columns);
            foreach (RepositorySupport::rows($scoped->toArray()) as $row) {
                $tuple = RepositorySupport::tuple($row, $definition->relatedColumns);
                if ($tuple !== null) {
                    $matches[RepositorySupport::tupleKey($tuple)][] = array_diff_key($row, $extra);
                }
            }
        }

        $many = $definition->type === RelationDefinition::HAS_MANY;
        foreach ($parents as &$parent) {
            $tuple = RepositorySupport::tuple($parent, $definition->parentColumns);
            $found = $tuple === null ? [] : ($matches[RepositorySupport::tupleKey($tuple)] ?? []);
            $parent[$as] = $many ? $found : ($found[0] ?? null);
        }

        return $parents;
    }

    /**
     * @param list<array<string,mixed>> $parents
     * @param null|callable(QueryBuilder):void $constraint
     * @return list<array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function many(
        array $parents,
        string $as,
        RelationDefinition $definition,
        ?callable $constraint,
    ): array {
        $related = $this->fetchRelated($parents, $definition, $constraint);
        $grouped = [];

        foreach ($related as $row) {
            $grouped[RepositorySupport::key($row[$definition->relatedKey] ?? null)][] = $row;
        }

        foreach ($parents as &$parent) {
            $parent[$as] = $grouped[RepositorySupport::key($parent[$definition->parentKey] ?? null)] ?? [];
        }
        unset($parent);

        return $parents;
    }

    /**
     * @param list<array<string,mixed>> $parents
     * @param null|callable(QueryBuilder):void $constraint
     * @return list<array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function manyToMany(
        array $parents,
        string $as,
        RelationDefinition $definition,
        ?callable $constraint,
    ): array {
        $pivotParentKey = RepositorySupport::column($definition->pivotParentKey
            ?? throw new InvalidArgumentException('Many-to-many relation requires a pivot parent key.'));
        $pivotRelatedKey = RepositorySupport::column($definition->pivotRelatedKey
            ?? throw new InvalidArgumentException('Many-to-many relation requires a pivot related key.'));

        $parentValues = RepositorySupport::uniqueValues(array_column($parents, $definition->parentKey));
        $pivotRows = [];
        $batchSize = max(1, $this->parentConnection->safeBatchSize(requested: $this->batchSize));
        $pivotColumns = $this->pivotProjection($definition, $pivotParentKey, $pivotRelatedKey);

        foreach (array_chunk($parentValues, $batchSize) as $chunk) {
            $query = $definition->pivotQuery($this->parentConnection, ordered: true)
                ->select($pivotColumns)
                ->whereIn($pivotParentKey, $chunk);

            array_push($pivotRows, ...RepositorySupport::rows($query->get()));
        }

        $relatedRows = $this->fetchByValues(
            RepositorySupport::uniqueValues(array_column($pivotRows, $pivotRelatedKey)),
            $definition,
            $constraint,
        );
        $relatedByKey = [];

        foreach ($relatedRows as $row) {
            $relatedByKey[RepositorySupport::key($row[$definition->relatedKey] ?? null)] = $row;
        }

        $matchesByParent = [];
        foreach ($pivotRows as $pivot) {
            $relatedKey = RepositorySupport::key($pivot[$pivotRelatedKey] ?? null);
            if (!isset($relatedByKey[$relatedKey])) {
                continue;
            }
            $row = $relatedByKey[$relatedKey];
            if ($definition->pivotColumns !== []) {
                $row[$definition->pivotAccessor] = $this->pivotAttributes($pivot, $definition->pivotColumns);
            }
            $matchesByParent[RepositorySupport::key($pivot[$pivotParentKey] ?? null)][] = $row;
        }
        foreach ($parents as &$parent) {
            $parent[$as] = $matchesByParent[RepositorySupport::key($parent[$definition->parentKey] ?? null)] ?? [];
        }
        unset($parent);

        return $parents;
    }

    /**
     * @param list<array<string,mixed>> $parents
     * @param null|callable(QueryBuilder):void $constraint
     * @return list<array<string,mixed>>
     * @throws \InvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function morphTo(
        array $parents,
        string $as,
        RelationDefinition $definition,
        ?callable $constraint,
    ): array {
        $typeColumn = RepositorySupport::column($definition->morphTypeColumn
            ?? throw new InvalidArgumentException('Morph-to relation requires a type column.'));
        $idColumn = RepositorySupport::column($definition->morphIdColumn
            ?? throw new InvalidArgumentException('Morph-to relation requires an id column.'));
        $groupedValues = $this->groupMorphValues($parents, $as, $definition, $typeColumn, $idColumn);
        $indexed = $this->fetchMorphRows($groupedValues, $definition, $constraint);

        foreach ($parents as &$parent) {
            $type = $parent[$typeColumn] ?? null;
            $id = $parent[$idColumn] ?? null;
            $parent[$as] = is_string($type) && $id !== null
                ? ($indexed[$type][RepositorySupport::key($id)] ?? null)
                : null;
        }
        unset($parent);

        return $parents;
    }

    /**
     * @param list<array<string,mixed>> $parents
     * @param null|callable(QueryBuilder):void $constraint
     * @return list<array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function one(
        array $parents,
        string $as,
        RelationDefinition $definition,
        ?callable $constraint,
    ): array {
        $related = $this->fetchRelated($parents, $definition, $constraint);
        $indexed = [];

        foreach ($related as $row) {
            $key = RepositorySupport::key($row[$definition->relatedKey] ?? null);
            $indexed[$key] ??= $row;
        }

        foreach ($parents as &$parent) {
            $parent[$as] = $indexed[RepositorySupport::key($parent[$definition->parentKey] ?? null)] ?? null;
        }
        unset($parent);

        return $parents;
    }

    /**
     * @param array<string,mixed> $pivot
     * @param list<string> $columns
     * @return array<string,mixed>
     */
    private function pivotAttributes(array $pivot, array $columns): array
    {
        $attributes = [];
        foreach ($columns as $column) {
            if (array_key_exists($column, $pivot)) {
                $attributes[$column] = $pivot[$column];
            }
        }

        return $attributes;
    }

    /**
     * @return list<string>
     * @throws \InvalidArgumentException
     */
    private function pivotProjection(
        RelationDefinition $definition,
        string $pivotParentKey,
        string $pivotRelatedKey,
    ): array {
        $columns = [$pivotParentKey => true, $pivotRelatedKey => true];

        if ($definition->type === RelationDefinition::MORPH_TO_MANY && $definition->morphTypeColumn !== null) {
            $columns[RepositorySupport::column($definition->morphTypeColumn)] = true;
        }

        foreach ($definition->pivotColumns as $column) {
            $columns[RepositorySupport::column($column)] = true;
        }

        return array_keys($columns);
    }
}
