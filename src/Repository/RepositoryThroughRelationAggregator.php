<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Repository;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Query\Expression;
use Infocyph\DBLayer\Query\QueryBuilder;
use Infocyph\DBLayer\Support\Numeric;
use InvalidArgumentException;

/** Aggregate through relations without hydrating final relation graphs. */
final readonly class RepositoryThroughRelationAggregator
{
    /**
     * @throws \InvalidArgumentException
     */
    public function __construct(private int $batchSize = 500)
    {
        if ($batchSize < 1) {
            throw new InvalidArgumentException('Relation batch size must be at least one.');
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
    public function aggregate(
        array $parents,
        RelationDefinition $definition,
        string $function,
        string $column,
        ?callable $constraint = null,
    ): array {
        [$parentByThrough, $relatedValues] = $this->throughMap($parents, $definition);
        if ($relatedValues === []) {
            return [];
        }

        return $function === 'avg'
            ? $this->aggregateAverage($definition, $column, $constraint, $parentByThrough, $relatedValues)
            : $this->aggregateScalar($definition, $function, $column, $constraint, $parentByThrough, $relatedValues);
    }

    /**
     * @param list<array<string,mixed>> $parents
     * @param non-empty-list<RelationDefinition> $path
     * @param null|callable(QueryBuilder):void $constraint
     * @return array<string,mixed>
     * @throws \Throwable
     */
    public function aggregateNested(Connection $connection, array $parents, array $path, string $function, string $column, ?callable $constraint): array
    {
        if (!in_array($function, ['avg', 'count', 'max', 'min', 'sum'], true)
            || ($function !== 'count' && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $column) !== 1)) {
            throw new InvalidArgumentException('Nested aggregates require a supported function and an unqualified leaf column.');
        }

        $builder = $connection->query();
        $previousAlias = '';
        $first = $path[0];
        foreach ($path as $index => $definition) {
            $related = $this->nestedRelated($connection, $definition);
            $query = $related::query();
            $definition->applyScopes($query, $index === count($path) - 1 ? $constraint : null);
            $alias = '__relation_' . $index;
            $this->joinNested($builder, $query->raw()->select('*'), $definition, $alias, $previousAlias);
            $previousAlias = $alias;
        }

        $keys = $first->relatedColumns === [] ? [$first->relatedKey] : $first->relatedColumns;
        $qualified = array_map(static fn(string $key): string => '__relation_0.' . $key, $keys);
        $leftKeys = $first->parentColumns === [] ? [$first->parentKey] : $first->parentColumns;
        $tuples = RepositorySupport::relatedTuples($parents, $leftKeys, $qualified);
        $builder->select(Expression::make(strtoupper($function) . '(' . ($function === 'count' ? '*' : $previousAlias . '.' . $column) . ') AS aggregate'))->groupBy(...$qualified);
        foreach (array_combine($qualified, $keys) as $qualifiedKey => $key) {
            $builder->addSelectAs($qualifiedKey, $key);
        }

        return RepositorySupport::aggregateTuples($connection, $builder, $tuples, $keys, $first->parentColumns !== [], $this->batchSize);
    }

    /**
     * @param null|callable(QueryBuilder):void $constraint
     * @param array<string,string> $parentByThrough
     * @param list<int|float|string|bool> $relatedValues
     * @return array<string,mixed>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function aggregateAverage(
        RelationDefinition $definition,
        string $column,
        ?callable $constraint,
        array $parentByThrough,
        array $relatedValues,
    ): array {
        /** @var array<string,array{sum:float,count:int}> $states */
        $states = [];

        foreach ($this->aggregateRows($definition, 'avg', $column, $constraint, $relatedValues) as $row) {
            $parent = $this->parentIdentity($row, $definition, $parentByThrough);
            if ($parent === null) {
                continue;
            }

            $state = $states[$parent] ?? ['sum' => 0.0, 'count' => 0];
            $state['sum'] += Numeric::toFloat($row['aggregate_sum'] ?? null);
            $state['count'] += Numeric::toInt($row['aggregate_count'] ?? null);
            $states[$parent] = $state;
        }

        $result = [];
        foreach ($states as $parent => $state) {
            $result[$parent] = $state['count'] > 0 ? $state['sum'] / (float) $state['count'] : null;
        }

        return $result;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    private function aggregateBuilder(QueryBuilder $builder, string $relatedKey, string $function, string $column): QueryBuilder
    {
        if ($function === 'avg') {
            return $builder->select(
                $relatedKey,
                Expression::make(sprintf('SUM(%s) AS aggregate_sum', $column)),
                Expression::make(sprintf('COUNT(%s) AS aggregate_count', $column)),
            );
        }

        $aggregateColumn = $function === 'count' ? '*' : $column;

        return $builder->select(
            $relatedKey,
            Expression::make(sprintf('%s(%s) AS aggregate', strtoupper($function), $aggregateColumn)),
        );
    }

    /**
     * @param null|callable(QueryBuilder):void $constraint
     * @param list<int|float|string|bool> $relatedValues
     * @return iterable<array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function aggregateRows(
        RelationDefinition $definition,
        string $function,
        string $column,
        ?callable $constraint,
        array $relatedValues,
    ): iterable {
        $related = $definition->related
            ?? throw new InvalidArgumentException('Through aggregate requires a related repository.');
        $relatedKey = RepositorySupport::column($definition->relatedKey);
        $batchSize = max(1, $related::connection()->safeBatchSize(requested: $this->batchSize));

        foreach (array_chunk($relatedValues, $batchSize) as $chunk) {
            $query = $related::query()->apply(static function (QueryBuilder $builder) use ($relatedKey, $chunk): void {
                $builder->whereIn($relatedKey, $chunk);
            });
            $definition->applyScopes($query, $constraint);
            $builder = $this->aggregateBuilder($query->raw(), $relatedKey, $function, $column);

            foreach ($builder->groupBy($relatedKey)->get() as $candidateRow) {
                $row = RepositorySupport::row($candidateRow);
                if ($row !== null) {
                    yield $row;
                }
            }
        }
    }

    /**
     * @param null|callable(QueryBuilder):void $constraint
     * @param array<string,string> $parentByThrough
     * @param list<int|float|string|bool> $relatedValues
     * @return array<string,mixed>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function aggregateScalar(
        RelationDefinition $definition,
        string $function,
        string $column,
        ?callable $constraint,
        array $parentByThrough,
        array $relatedValues,
    ): array {
        $states = [];

        foreach ($this->aggregateRows($definition, $function, $column, $constraint, $relatedValues) as $row) {
            $parent = $this->parentIdentity($row, $definition, $parentByThrough);
            if ($parent === null) {
                continue;
            }

            $value = $row['aggregate'] ?? null;
            $states[$parent] = $this->mergeScalar($function, $states[$parent] ?? null, $value);
        }

        return $states;
    }

    /** @throws \Throwable */
    private function joinNested(QueryBuilder $builder, QueryBuilder $related, RelationDefinition $definition, string $alias, string $previous): void
    {
        if ($previous === '') {
            $builder->fromSub($related, $alias);

            return;
        }
        $parentKeys = $definition->parentColumns === [] ? [$definition->parentKey] : $definition->parentColumns;
        $relatedKeys = $definition->relatedColumns === [] ? [$definition->relatedKey] : $definition->relatedColumns;
        $builder->joinSub($related, $alias, $previous . '.' . $parentKeys[0], '=', $alias . '.' . $relatedKeys[0]);
        foreach (array_slice(array_combine($parentKeys, $relatedKeys), 1) as $parent => $relatedKey) {
            $builder->whereColumn($previous . '.' . $parent, '=', $alias . '.' . $relatedKey);
        }
    }

    private function mergeScalar(string $function, mixed $current, mixed $value): mixed
    {
        return match ($function) {
            'count' => Numeric::toInt($current) + Numeric::toInt($value),
            'sum' => Numeric::toFloat($current) + Numeric::toFloat($value),
            'min' => $current === null || RepositorySupport::compare($value, $current) < 0 ? $value : $current,
            'max' => $current === null || RepositorySupport::compare($value, $current) > 0 ? $value : $current,
            default => $current,
        };
    }

    /**
     * @return class-string<TableRepository>
     * @throws \Throwable
     */
    private function nestedRelated(Connection $connection, RelationDefinition $definition): string
    {
        $related = $definition->related ?? throw new InvalidArgumentException('Nested aggregates require a related repository.');
        if ($related::connection() !== $connection || $definition->through !== null || $definition->oneOfManyAggregate !== null
            || !in_array($definition->type, [RelationDefinition::BELONGS_TO, RelationDefinition::HAS_ONE, RelationDefinition::HAS_MANY], true)) {
            throw new InvalidArgumentException('Nested aggregates require direct relations on the same connection.');
        }

        return $related;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,string> $parentByThrough
     *
     * @throws InvalidArgumentException
     */
    private function parentIdentity(array $row, RelationDefinition $definition, array $parentByThrough): ?string
    {
        $throughIdentity = RepositorySupport::key($row[$definition->relatedKey] ?? null);

        return $parentByThrough[$throughIdentity] ?? null;
    }

    /**
     * @param list<array<string,mixed>> $parents
     * @return array{0:array<string,string>,1:list<int|float|string|bool>}
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function throughMap(array $parents, RelationDefinition $definition): array
    {
        $through = $definition->through
            ?? throw new InvalidArgumentException('Through aggregate requires an intermediate repository.');
        $parentKey = RepositorySupport::column($definition->throughParentKey
            ?? throw new InvalidArgumentException('Through aggregate requires an intermediate parent key.'));
        $throughKey = RepositorySupport::column($definition->throughKey
            ?? throw new InvalidArgumentException('Through aggregate requires an intermediate local key.'));
        $parentValues = RepositorySupport::uniqueValues(array_column($parents, $definition->parentKey));
        if ($parentValues === []) {
            return [[], []];
        }

        /** @var list<array<string,mixed>> $rows */
        $rows = [];
        $batchSize = max(1, $through::connection()->safeBatchSize(requested: $this->batchSize));
        foreach (array_chunk($parentValues, $batchSize) as $chunk) {
            $query = $through::query()->apply(static function (QueryBuilder $builder) use ($parentKey, $chunk): void {
                $builder->whereIn($parentKey, $chunk);
            });
            foreach ($query->get([$parentKey, $throughKey]) as $candidateRow) {
                $row = RepositorySupport::row($candidateRow);
                if ($row !== null) {
                    $rows[] = $row;
                }
            }
        }

        $parentByThrough = [];
        foreach ($rows as $row) {
            $throughValue = $row[$throughKey] ?? null;
            $parentValue = $row[$parentKey] ?? null;
            if ($throughValue !== null && $parentValue !== null) {
                $parentByThrough[RepositorySupport::key($throughValue)] = RepositorySupport::key($parentValue);
            }
        }

        return [$parentByThrough, RepositorySupport::uniqueValues(array_column($rows, $throughKey))];
    }
}
