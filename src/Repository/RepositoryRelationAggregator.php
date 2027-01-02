<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Repository;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Query\Expression;
use Infocyph\DBLayer\Query\QueryBuilder;
use Infocyph\DBLayer\Support\Numeric;
use InvalidArgumentException;

/** Compute relation aggregates in bounded batches without hydrating full graphs. */
final readonly class RepositoryRelationAggregator
{
    private const array FUNCTIONS = ['avg', 'count', 'max', 'min', 'sum'];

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
     * @return array<string,mixed>
     * @throws \InvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function aggregate(
        array $parents,
        RelationDefinition $definition,
        string $function,
        string $column = '*',
        ?callable $constraint = null,
    ): array {
        if ($parents === []) {
            return [];
        }

        $function = strtolower(trim($function));
        if (!in_array($function, self::FUNCTIONS, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported relation aggregate [%s].', $function));
        }
        if ($function !== 'count') {
            $this->assertColumn($column);
        }

        if ($definition->oneOfManyAggregate !== null) {
            return $this->aggregateOneOfMany($parents, $definition, $function, $column, $constraint);
        }
        if ($definition->through !== null) {
            return new RepositoryThroughRelationAggregator($this->batchSize)
                ->aggregate($parents, $definition, $function, $column, $constraint);
        }

        return match ($definition->type) {
            RelationDefinition::BELONGS_TO_MANY,
            RelationDefinition::MORPH_TO_MANY => $this->aggregatePivot($parents, $definition, $function, $column, $constraint),
            RelationDefinition::MORPH_TO => $this->aggregateMorphTo($parents, $definition, $function, $column, $constraint),
            default => $this->aggregateDirect($parents, $definition, $function, $column, $constraint),
        };
    }

    /**
     * @param array<string,mixed> $parent
     *
     * @throws InvalidArgumentException
     */
    public function parentIdentity(array $parent, RelationDefinition $definition): string
    {
        if ($definition->type !== RelationDefinition::MORPH_TO) {
            return RepositorySupport::key($parent[$definition->parentKey] ?? null);
        }

        $typeColumn = $definition->morphTypeColumn
            ?? throw new InvalidArgumentException('Morph-to relation requires a type column.');
        $idColumn = $definition->morphIdColumn
            ?? throw new InvalidArgumentException('Morph-to relation requires an id column.');

        return 'morph:' . RepositorySupport::key($parent[$typeColumn] ?? null)
            . ':' . RepositorySupport::key($parent[$idColumn] ?? null);
    }

    private function accumulate(mixed $state, string $function, mixed $value): mixed
    {
        return match ($function) {
            'count' => Numeric::toInt($state) + 1,
            'sum' => Numeric::toFloat($state) + Numeric::toFloat($value),
            'avg' => $this->accumulateAverage($state, $value),
            'min' => $state === null || RepositorySupport::compare($value, $state) < 0 ? $value : $state,
            'max' => $state === null || RepositorySupport::compare($value, $state) > 0 ? $value : $state,
            default => $state,
        };
    }

    /** @return array{sum:float,count:int} */
    private function accumulateAverage(mixed $state, mixed $value): array
    {
        $current = is_array($state) ? $state : [];
        $sum = Numeric::toFloat($current['sum'] ?? null);
        $count = Numeric::toInt($current['count'] ?? null);

        return ['sum' => $sum + Numeric::toFloat($value), 'count' => $count + 1];
    }

    /**
     * @param list<array<string,mixed>> $parents
     * @param null|callable(QueryBuilder):void $constraint
     * @return array<string,mixed>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function aggregateDirect(
        array $parents,
        RelationDefinition $definition,
        string $function,
        string $column,
        ?callable $constraint,
    ): array {
        $related = $definition->related
            ?? throw new InvalidArgumentException('Direct relation requires a related repository.');
        $relatedKey = RepositorySupport::column($definition->relatedKey);
        $values = RepositorySupport::uniqueValues(array_column($parents, $definition->parentKey));
        if ($values === []) {
            return [];
        }

        $batchSize = $related::connection()->safeBatchSize(requested: $this->batchSize);
        $aggregates = [];
        $aggregateExpression = $this->aggregateExpression($function, $column);

        foreach (array_chunk($values, $batchSize) as $chunk) {
            $query = $related::query()->apply(static function (QueryBuilder $query) use ($definition, $relatedKey, $chunk): void {
                $query->whereIn($relatedKey, $chunk);
                if (
                    in_array($definition->type, [RelationDefinition::MORPH_ONE, RelationDefinition::MORPH_MANY], true)
                    && $definition->morphTypeColumn !== null
                    && $definition->morphAlias !== null
                ) {
                    $query->where(RepositorySupport::column($definition->morphTypeColumn), '=', $definition->morphAlias);
                }
            });
            $this->applyConstraints($query, $definition, $constraint);

            foreach (RepositorySupport::rows($query->raw()->select($relatedKey, $aggregateExpression)->groupBy($relatedKey)->get()) as $row) {
                $aggregates[RepositorySupport::key($row[$relatedKey] ?? null)] = $row['aggregate'] ?? null;
            }
        }

        return $aggregates;
    }

    private function aggregateExpression(string $function, string $column): Expression
    {
        $function = strtoupper($function);
        $column = $function === 'COUNT' ? '*' : $column;

        return Expression::make(sprintf('%s(%s) AS aggregate', $function, $column));
    }

    /**
     * @param array<string,mixed> $result
     * @param list<mixed> $values
     * @param null|callable(QueryBuilder):void $constraint
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function aggregateMorphGroup(
        array &$result,
        string $type,
        array $values,
        RelationDefinition $definition,
        string $function,
        string $column,
        ?callable $constraint,
    ): void {
        $related = $definition->morphMap[$type];
        $relatedKey = RepositorySupport::column($definition->relatedKey);
        $batchSize = $related::connection()->safeBatchSize(requested: $this->batchSize);

        foreach (array_chunk($values, $batchSize) as $chunk) {
            $query = $related::query()->apply(static function (QueryBuilder $builder) use ($relatedKey, $chunk): void {
                $builder->whereIn($relatedKey, $chunk);
            });
            $this->applyConstraints($query, $definition, $constraint);
            $columns = $function === 'count' ? [$relatedKey] : [$relatedKey, RepositorySupport::column($column)];

            foreach (RepositorySupport::rows($query->get($columns)) as $row) {
                $identity = 'morph:' . RepositorySupport::key($type) . ':' . RepositorySupport::key($row[$relatedKey] ?? null);
                $result[$identity] = $function === 'count' ? 1 : $this->singleValueAggregate($function, $row[$column] ?? null);
            }
        }
    }

    /**
     * @param list<array<string,mixed>> $parents
     * @param null|callable(QueryBuilder):void $constraint
     * @return array<string,mixed>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function aggregateMorphTo(
        array $parents,
        RelationDefinition $definition,
        string $function,
        string $column,
        ?callable $constraint,
    ): array {
        $groups = $this->morphGroups($parents, $definition);
        $result = [];

        foreach ($groups as $type => $values) {
            $this->aggregateMorphGroup($result, $type, array_values($values), $definition, $function, $column, $constraint);
        }

        return $result;
    }

    /**
     * @param list<array<string,mixed>> $parents
     * @param null|callable(QueryBuilder):void $constraint
     * @return array<string,mixed>
     * @throws \InvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function aggregateOneOfMany(
        array $parents,
        RelationDefinition $definition,
        string $function,
        string $column,
        ?callable $constraint,
    ): array {
        $projection = $function === 'count'
            ? [$definition->relatedKey]
            : [$definition->relatedKey, $column];
        $selectedDefinition = $definition->select(array_values(array_unique($projection)));
        $alias = '__one_of_many_aggregate';
        $rows = new RepositoryRelationLoader($this->parentConnection, $this->batchSize)
            ->load($parents, $alias, $selectedDefinition, $constraint);
        $result = [];

        foreach ($rows as $parent) {
            $related = $parent[$alias] ?? null;
            if (!is_array($related)) {
                continue;
            }

            $identity = RepositorySupport::key($parent[$definition->parentKey] ?? null);
            $result[$identity] = match ($function) {
                'count' => 1,
                'sum', 'avg' => is_numeric($related[$column] ?? null) ? (+$related[$column]) : 0,
                'min', 'max' => $related[$column] ?? null,
                default => null,
            };
        }

        return $result;
    }

    /**
     * @param list<array<string,mixed>> $parents
     * @param null|callable(QueryBuilder):void $constraint
     * @return array<string,mixed>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function aggregatePivot(
        array $parents,
        RelationDefinition $definition,
        string $function,
        string $column,
        ?callable $constraint,
    ): array {
        $pivotRows = $this->pivotRows($parents, $definition);
        if ($pivotRows === []) {
            return [];
        }

        $relatedValues = $this->pivotRelatedValues($pivotRows, $definition, $function, $column, $constraint);

        return $this->reducePivot($pivotRows, $relatedValues, $definition, $function);
    }

    /** @param null|callable(QueryBuilder):void $constraint */
    private function applyConstraints(RepositoryQuery $query, RelationDefinition $definition, ?callable $constraint): void
    {
        if ($definition->scope !== null) {
            $scope = $definition->scope;
            $query->apply($scope);
        }
        if ($constraint !== null) {
            $query->apply($constraint);
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     */
    private function applyPivotMorphConstraint(QueryBuilder $query, RelationDefinition $definition): void
    {
        if ($definition->type !== RelationDefinition::MORPH_TO_MANY) {
            return;
        }

        $query->where(
            RepositorySupport::column($definition->morphTypeColumn
                ?? throw new InvalidArgumentException('Polymorphic pivot relation requires a type column.')),
            '=',
            $definition->morphAlias
                ?? throw new InvalidArgumentException('Polymorphic pivot relation requires a morph alias.'),
        );
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function assertColumn(string $column): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/D', trim($column)) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid aggregate column [%s].', $column));
        }
    }

    private function finalize(mixed $state, string $function): mixed
    {
        if ($function !== 'avg' || !is_array($state)) {
            return $function === 'avg' ? null : $state;
        }

        $count = Numeric::toInt($state['count'] ?? null);

        return $count > 0 ? Numeric::toFloat($state['sum'] ?? null) / (float) $count : null;
    }

    /**
     * @param list<array<string,mixed>> $parents
     * @return array<string,array<string,mixed>>
     * @throws \InvalidArgumentException
     */
    private function morphGroups(array $parents, RelationDefinition $definition): array
    {
        $typeColumn = $definition->morphTypeColumn
            ?? throw new InvalidArgumentException('Morph-to relation requires a type column.');
        $idColumn = $definition->morphIdColumn
            ?? throw new InvalidArgumentException('Morph-to relation requires an id column.');
        $groups = [];

        foreach ($parents as $parent) {
            $type = $parent[$typeColumn] ?? null;
            $id = $parent[$idColumn] ?? null;
            if ($type === null || $id === null) {
                continue;
            }
            if (!is_string($type) || !isset($definition->morphMap[$type])) {
                throw new InvalidArgumentException('Morph-to aggregate encountered an unmapped discriminator.');
            }
            $groups[$type][RepositorySupport::key($id)] = $id;
        }

        return $groups;
    }

    /**
     * @param list<array<string,mixed>> $pivotRows
     * @param null|callable(QueryBuilder):void $constraint
     * @return array<string,mixed>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function pivotRelatedValues(
        array $pivotRows,
        RelationDefinition $definition,
        string $function,
        string $column,
        ?callable $constraint,
    ): array {
        $pivotRelatedKey = $definition->pivotRelatedKey
            ?? throw new InvalidArgumentException('Many-to-many relation requires a pivot related key.');
        $related = $definition->related
            ?? throw new InvalidArgumentException('Many-to-many relation requires a related repository.');
        $relatedKey = RepositorySupport::column($definition->relatedKey);
        $relatedIds = RepositorySupport::uniqueValues(array_column($pivotRows, $pivotRelatedKey));
        $batchSize = $related::connection()->safeBatchSize(requested: $this->batchSize);
        $values = [];

        foreach (array_chunk($relatedIds, $batchSize) as $chunk) {
            $query = $related::query()->apply(static function (QueryBuilder $builder) use ($relatedKey, $chunk): void {
                $builder->whereIn($relatedKey, $chunk);
            });
            $this->applyConstraints($query, $definition, $constraint);
            $columns = $function === 'count' ? [$relatedKey] : [$relatedKey, RepositorySupport::column($column)];

            foreach (RepositorySupport::rows($query->get($columns)) as $row) {
                $values[RepositorySupport::key($row[$relatedKey] ?? null)] = $function === 'count' ? 1 : ($row[$column] ?? null);
            }
        }

        return $values;
    }

    /**
     * @param list<array<string,mixed>> $parents
     * @return list<array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function pivotRows(array $parents, RelationDefinition $definition): array
    {
        $pivotTable = $definition->pivotTable
            ?? throw new InvalidArgumentException('Many-to-many relation requires a pivot table.');
        $parentKey = RepositorySupport::column($definition->pivotParentKey
            ?? throw new InvalidArgumentException('Many-to-many relation requires a pivot parent key.'));
        $relatedKey = RepositorySupport::column($definition->pivotRelatedKey
            ?? throw new InvalidArgumentException('Many-to-many relation requires a pivot related key.'));
        $parentValues = RepositorySupport::uniqueValues(array_column($parents, $definition->parentKey));
        $batchSize = $this->parentConnection->safeBatchSize(requested: $this->batchSize);
        $rows = [];

        foreach (array_chunk($parentValues, $batchSize) as $chunk) {
            $query = $this->parentConnection->table($pivotTable)->select([$parentKey, $relatedKey])->whereIn($parentKey, $chunk);
            $this->applyPivotMorphConstraint($query, $definition);

            array_push($rows, ...RepositorySupport::rows($query->get()));
        }

        return $rows;
    }

    /**
     * @param list<array<string,mixed>> $pivotRows
     * @param array<string,mixed> $relatedValues
     *
     * @return array<string,mixed>
     *
     * @throws InvalidArgumentException
     */
    private function reducePivot(
        array $pivotRows,
        array $relatedValues,
        RelationDefinition $definition,
        string $function,
    ): array {
        $pivotParentKey = $definition->pivotParentKey
            ?? throw new InvalidArgumentException('Many-to-many relation requires a pivot parent key.');
        $pivotRelatedKey = $definition->pivotRelatedKey
            ?? throw new InvalidArgumentException('Many-to-many relation requires a pivot related key.');
        $states = [];

        foreach ($pivotRows as $pivot) {
            $relatedIdentity = RepositorySupport::key($pivot[$pivotRelatedKey] ?? null);
            if (!array_key_exists($relatedIdentity, $relatedValues)) {
                continue;
            }

            $parentIdentity = RepositorySupport::key($pivot[$pivotParentKey] ?? null);
            $states[$parentIdentity] = $this->accumulate($states[$parentIdentity] ?? null, $function, $relatedValues[$relatedIdentity]);
        }

        foreach ($states as $parentIdentity => $state) {
            $states[$parentIdentity] = $this->finalize($state, $function);
        }

        return $states;
    }

    private function singleValueAggregate(string $function, mixed $value): mixed
    {
        return match ($function) {
            'sum', 'avg' => Numeric::toFloat($value),
            'min', 'max' => $value,
            default => $value,
        };
    }
}
