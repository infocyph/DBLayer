<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Repository\Concerns;

use Infocyph\DBLayer\Query\QueryBuilder;
use Infocyph\DBLayer\Repository\RelationDefinition;
use Infocyph\DBLayer\Repository\RepositoryRelationAggregator;
use Infocyph\DBLayer\Repository\RepositorySupport;
use Infocyph\DBLayer\Repository\RepositoryThroughRelationAggregator;
use InvalidArgumentException;

trait RepositoryQueryAggregates
{
    /**
     * @param null|callable(QueryBuilder):void $constraint
     * @throws \InvalidArgumentException
     */
    public function withAggregate(
        string $relation,
        string $column,
        string $function,
        ?string $alias = null,
        ?callable $constraint = null,
    ): self {
        $function = strtolower(trim($function));
        if (!in_array($function, ['avg', 'count', 'max', 'min', 'sum'], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported relation aggregate [%s].', $function));
        }

        $this->registerAggregate(
            $relation,
            $function,
            $function === 'count' ? '*' : $column,
            $alias,
            $constraint,
            false,
        );

        return $this;
    }

    /**
     * @param null|callable(QueryBuilder):void $constraint
     * @throws \InvalidArgumentException
     */
    public function withAvg(string $relation, string $column, ?string $alias = null, ?callable $constraint = null): self
    {
        return $this->withAggregate($relation, $column, 'avg', $alias, $constraint);
    }

    /**
     * @param string|array<int|string,string|callable(QueryBuilder):void> ...$relations
     * @throws \InvalidArgumentException
     */
    public function withCount(string|array ...$relations): self
    {
        $this->registerAggregateList('count', '*', false, $relations);

        return $this;
    }

    /**
     * @param string|array<int|string,string|callable(QueryBuilder):void> ...$relations
     * @throws \InvalidArgumentException
     */
    public function withExists(string|array ...$relations): self
    {
        $this->registerAggregateList('count', '*', true, $relations);

        return $this;
    }

    /**
     * @param null|callable(QueryBuilder):void $constraint
     * @throws \InvalidArgumentException
     */
    public function withMax(string $relation, string $column, ?string $alias = null, ?callable $constraint = null): self
    {
        return $this->withAggregate($relation, $column, 'max', $alias, $constraint);
    }

    /**
     * @param null|callable(QueryBuilder):void $constraint
     * @throws \InvalidArgumentException
     */
    public function withMin(string $relation, string $column, ?string $alias = null, ?callable $constraint = null): self
    {
        return $this->withAggregate($relation, $column, 'min', $alias, $constraint);
    }

    /**
     * @param null|callable(QueryBuilder):void $constraint
     * @throws \InvalidArgumentException
     */
    public function withSum(string $relation, string $column, ?string $alias = null, ?callable $constraint = null): self
    {
        return $this->withAggregate($relation, $column, 'sum', $alias, $constraint);
    }

    private function aggregateAlias(string $relation, string $function, string $column, bool $exists): string
    {
        $relation = str_replace('.', '_', $relation);
        if ($exists) {
            return $relation . '_exists';
        }
        if ($function === 'count') {
            return $relation . '_count';
        }

        $column = preg_replace('/[^A-Za-z0-9_]+/', '_', $column) ?? $column;

        return sprintf('%s_%s_%s', $relation, $function, trim($column, '_'));
    }

    /**
     * @return non-empty-list<RelationDefinition>
     * @throws InvalidArgumentException
     */
    private function aggregatePath(string $relation): array
    {
        $segments = $this->relationPath($relation);
        $parent = $this->definition;
        $definitions = [];
        foreach ($segments as $index => $segment) {
            $definition = $parent->relations[$segment] ?? throw new InvalidArgumentException(sprintf('Unknown relation [%s].', $segment));
            $definitions[] = $definition;
            if ($index < count($segments) - 1) {
                $related = $definition->related ?? throw new InvalidArgumentException('Nested aggregates require an explicit related repository.');
                $parent = $related::definition();
            }
        }

        return $definitions;
    }

    private function aggregateProjectionValue(bool $exists, string $function, mixed $value): mixed
    {
        if ($exists) {
            return $this->numericInt($value) > 0;
        }

        return $function === 'count' ? $this->numericInt($value) : $value;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function assertAggregateAlias(string $alias): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $alias) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid relation projection alias [%s].', $alias));
        }
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     * @throws \InvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function loadAggregates(array $rows): array
    {
        if ($rows === [] || $this->requestedAggregates === []) {
            return $rows;
        }

        $aggregator = new RepositoryRelationAggregator($this->connection);

        foreach ($this->requestedAggregates as $alias => $request) {
            $path = $this->aggregatePath($request['relation']);
            $definition = $path[0];
            $values = count($path) === 1
                ? $aggregator->aggregate($rows, $definition, $request['function'], $request['column'], $request['constraint'])
                : new RepositoryThroughRelationAggregator()->aggregateNested($this->connection, $rows, $path, $request['function'], $request['column'], $request['constraint']);

            foreach ($rows as &$row) {
                $value = $values[$aggregator->parentIdentity($row, $definition)] ?? null;
                $row[$alias] = $this->aggregateProjectionValue($request['exists'], $request['function'], $value);
            }
            unset($row);
        }

        return $rows;
    }

    private function numericInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @return array{0:string,1:?string}
     * @throws \InvalidArgumentException
     */
    private function parseAggregateAlias(string $expression): array
    {
        $parts = preg_split('/\s+as\s+/i', trim($expression), 2);
        $relation = trim($parts[0] ?? '');
        $alias = isset($parts[1]) ? trim($parts[1]) : null;

        if ($relation === '' || $alias === '') {
            throw new InvalidArgumentException('Relation name and optional alias must be non-empty.');
        }

        return [$relation, $alias];
    }

    /**
     * @param null|callable(QueryBuilder):void $constraint
     * @throws \InvalidArgumentException
     */
    private function registerAggregate(
        string $expression,
        string $function,
        string $column,
        ?string $alias,
        ?callable $constraint,
        bool $exists,
    ): void {
        [$relation, $inlineAlias] = $this->parseAggregateAlias($expression);
        $this->aggregatePath($relation);
        $alias ??= $inlineAlias ?? $this->aggregateAlias($relation, $function, $column, $exists);
        $this->assertAggregateAlias($alias);

        $this->requestedAggregates[$alias] = [
            'relation' => $relation,
            'function' => $function,
            'column' => $column,
            'constraint' => $constraint,
            'exists' => $exists,
        ];
    }

    /**
     * @param array<int|string,string|array<int|string,string|callable(QueryBuilder):void>> $relations
     * @throws \InvalidArgumentException
     */
    private function registerAggregateList(
        string $function,
        string $column,
        bool $exists,
        array $relations,
    ): void {
        foreach ($relations as $relation) {
            foreach (RepositorySupport::relationConstraints($relation) as [$name, $constraint]) {
                $this->registerAggregate($name, $function, $column, null, $constraint, $exists);
            }
        }
    }
}
