<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Repository\Concerns;

use Infocyph\DBLayer\Query\QueryBuilder;
use Infocyph\DBLayer\Repository\RelationDefinition;
use Infocyph\DBLayer\Repository\RepositoryPivotWriter;
use Infocyph\DBLayer\Repository\RepositoryRelationFilter;
use Infocyph\DBLayer\Repository\RepositoryRelationLoader;
use Infocyph\DBLayer\Repository\RepositorySupport;
use InvalidArgumentException;

trait RepositoryQueryRelations
{
    /**
     * @param array<string,mixed> $attributes
     * @throws \Throwable
     */
    public function attach(string $relation, int|string $parent, int|string $related, array $attributes = []): bool
    {
        return $this->pivotWriter($relation)->mutate($this->scopedMutationRepository(), $parent, [$related => $attributes], 'attach')['attached'] > 0;
    }

    /** @throws \Throwable */
    public function detach(string $relation, int|string $parent, int|string $related): int
    {
        return $this->pivotWriter($relation)->mutate($this->scopedMutationRepository(), $parent, [$related => []], 'detach')['detached'];
    }

    /**
     * @param array<int|string,array<string,mixed>> $related
     * @return array{attached:int,detached:int,updated:int}
     * @throws \Throwable
     */
    public function sync(string $relation, int|string $parent, array $related): array
    {
        return $this->pivotWriter($relation)->mutate($this->scopedMutationRepository(), $parent, $related, 'sync');
    }

    /**
     * @param array<string,mixed> $attributes
     * @throws \Throwable
     */
    public function updatePivot(string $relation, int|string $parent, int|string $related, array $attributes): int
    {
        return $this->pivotWriter($relation)->mutate($this->scopedMutationRepository(), $parent, [$related => $attributes], 'update')['updated'];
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
    public function whereDoesntHave(string $relation, ?callable $constraint = null): self
    {
        return $this->filterRelation($relation, $constraint, true);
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
    public function whereHas(string $relation, ?callable $constraint = null): self
    {
        return $this->filterRelation($relation, $constraint, false);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     * @throws \Infocyph\Runwire\Exception\CancelledException
     */
    public function whereRelation(
        string $relation,
        string $column,
        mixed $operator = null,
        mixed $value = null,
    ): self {
        if (func_num_args() === 3) {
            $value = $operator;
            $operator = '=';
        }

        if (!is_string($operator) || trim($operator) === '') {
            throw new InvalidArgumentException('Relation operator must be a non-empty string.');
        }

        $column = RepositorySupport::column($column);

        return $this->whereHas(
            $relation,
            static function (QueryBuilder $query) use ($column, $operator, $value): void {
                $query->where($column, $operator, $value);
            },
        );
    }

    /**
     * @param string|array<int|string,string|callable(QueryBuilder):void> ...$relations
     * @throws \InvalidArgumentException
     */
    public function with(string|array ...$relations): self
    {
        foreach ($relations as $relation) {
            foreach (RepositorySupport::relationConstraints($relation) as [$name, $constraint]) {
                $this->registerRelation($name, $constraint);
            }
        }

        return $this;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function directRelationDefinition(string $name): RelationDefinition
    {
        if (str_contains($name, '.')) {
            throw new InvalidArgumentException('Pivot writes require a direct relation name.');
        }

        return $this->relationDefinition($name);
    }

    /**
     * @param null|callable(QueryBuilder):void $constraint
     * @throws \Throwable
     */
    private function filterRelation(string $relation, ?callable $constraint, bool $not): self
    {
        $path = $this->relationPath($relation);
        $name = array_shift($path);
        new RepositoryRelationFilter($this->connection)->apply(
            $this,
            $this->relationDefinition($name),
            $constraint,
            $not,
            $path === [] ? null : implode('.', $path),
        );

        return $this;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array{0:list<array<string,mixed>>,1:array<int,int>}
     */
    private function flattenNestedRows(array $rows, string $name, bool $many): array
    {
        $flat = [];
        $sizes = [];

        foreach ($rows as $index => $row) {
            $value = $row[$name] ?? ($many ? [] : null);
            $items = $many ? $this->relationRows($value) : $this->singleRelationRows($value);
            $sizes[$index] = count($items);
            array_push($flat, ...$items);
        }

        return [$flat, $sizes];
    }

    private function isManyRelation(RelationDefinition $definition): bool
    {
        return in_array($definition->type, [
            RelationDefinition::BELONGS_TO_MANY,
            RelationDefinition::HAS_MANY,
            RelationDefinition::MORPH_MANY,
            RelationDefinition::MORPH_TO_MANY,
        ], true);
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
    private function loadRelations(array $rows): array
    {
        if ($rows === [] || $this->requestedRelations === []) {
            return $rows;
        }

        $loader = new RepositoryRelationLoader($this->connection);

        foreach ($this->relationGroups() as $name => $request) {
            $definition = $this->relationDefinition($name);
            $rows = $loader->load($rows, $name, $definition, $request['constraint']);

            if ($request['nested'] !== []) {
                $rows = $this->projectNested($rows, $name, $definition, $request['nested']);
            }
        }

        return $rows;
    }

    /** @throws InvalidArgumentException */
    private function pivotWriter(string $name): RepositoryPivotWriter
    {
        $definition = $this->directRelationDefinition($name);
        $related = $definition->related;
        if ($related === null || $definition->pivotTable === null || $definition->pivotParentKey === null || $definition->pivotRelatedKey === null
            || $this->definition->keyColumns !== [$definition->parentKey] || $related::definition()->keyColumns !== [$definition->relatedKey]) {
            throw new InvalidArgumentException('Pivot writes require an explicit pivot and single primary keys for both endpoints.');
        }

        return new RepositoryPivotWriter($this->connection, $definition, $related, $this->definition->table, $definition->pivotParentKey, $definition->pivotRelatedKey);
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param array<string,null|callable(QueryBuilder):void> $nested
     * @return list<array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function projectNested(
        array $rows,
        string $name,
        RelationDefinition $definition,
        array $nested,
    ): array {
        if ($definition->type === RelationDefinition::MORPH_TO) {
            return $this->projectNestedMorphTo($rows, $name, $definition, $nested);
        }

        $related = $definition->related
            ?? throw new InvalidArgumentException('Nested relation requires a related repository.');
        $many = $this->isManyRelation($definition);
        [$flat, $sizes] = $this->flattenNestedRows($rows, $name, $many);

        if ($flat === []) {
            return $rows;
        }

        $projected = $related::query()
            ->with($this->relationRequestArray($nested))
            ->project($flat);

        return $this->restoreNestedRows($rows, $name, $many, $sizes, $projected);
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param array<string,null|callable(QueryBuilder):void> $nested
     * @return list<array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function projectNestedMorphTo(
        array $rows,
        string $name,
        RelationDefinition $definition,
        array $nested,
    ): array {
        $typeColumn = $definition->morphTypeColumn
            ?? throw new InvalidArgumentException('Morph-to relation requires a type column.');
        /** @var array<string,list<array{index:int,row:array<string,mixed>}>> $groups */
        $groups = [];

        foreach ($rows as $index => $row) {
            $type = $row[$typeColumn] ?? null;
            $relatedRow = RepositorySupport::row($row[$name] ?? null);
            if (!is_string($type) || $relatedRow === null || !isset($definition->morphMap[$type])) {
                continue;
            }
            $groups[$type][] = ['index' => $index, 'row' => $relatedRow];
        }

        foreach ($groups as $type => $entries) {
            $related = $definition->morphMap[$type];
            $projected = $related::query()
                ->with($this->relationRequestArray($nested))
                ->project(array_map(
                    static fn(array $entry): array => $entry['row'],
                    $entries,
                ));

            foreach ($entries as $offset => $entry) {
                $rows[$entry['index']][$name] = $projected[$offset] ?? null;
            }
        }

        /** @var list<array<string,mixed>> $rows */
        return $rows;
    }

    /**
     * @param null|callable(QueryBuilder):void $constraint
     * @throws \InvalidArgumentException
     */
    private function registerRelation(string $path, ?callable $constraint): void
    {
        $segments = $this->relationPath($path);
        $this->relationDefinition($segments[0]);
        $this->requestedRelations[implode('.', $segments)] = $constraint;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function relationDefinition(string $name): RelationDefinition
    {
        $definition = $this->definition->relations[$name] ?? null;

        if (!$definition instanceof RelationDefinition) {
            throw new InvalidArgumentException(sprintf(
                'Relation [%s] is not defined for this repository.',
                $name,
            ));
        }

        return $definition;
    }

    /**
     * @return array<string,array{constraint:null|callable(QueryBuilder):void,nested:array<string,null|callable(QueryBuilder):void>}>
     */
    private function relationGroups(): array
    {
        $groups = [];

        foreach ($this->requestedRelations as $path => $constraint) {
            $parts = explode('.', $path, 2);
            $name = $parts[0];
            $nested = $parts[1] ?? null;
            $groups[$name] ??= ['constraint' => null, 'nested' => []];

            if ($nested === null) {
                $groups[$name]['constraint'] = $constraint;
            } else {
                $groups[$name]['nested'][$nested] = $constraint;
            }
        }

        return $groups;
    }

    /**
     * @return list<string>
     *
     * @throws \InvalidArgumentException
     */
    private function relationParentColumns(RelationDefinition $definition): array
    {
        if ($definition->type !== RelationDefinition::MORPH_TO) {
            return $definition->parentColumns === [] ? [$definition->parentKey] : $definition->parentColumns;
        }

        return array_values(array_unique([
            $definition->morphTypeColumn
                ?? throw new InvalidArgumentException('Morph-to relation requires a type column.'),
            $definition->morphIdColumn
                ?? throw new InvalidArgumentException('Morph-to relation requires an id column.'),
        ]));
    }

    /**
     * @return non-empty-list<string>
     * @throws InvalidArgumentException
     */
    private function relationPath(string $path): array
    {
        $path = trim($path);
        $segments = $path === '' ? [] : explode('.', $path);

        if ($segments === [] || in_array('', $segments, true)) {
            throw new InvalidArgumentException('Relation path must not be empty.');
        }
        if (count($segments) > $this->definition->maxRelationDepth) {
            throw new InvalidArgumentException(sprintf(
                'Relation path [%s] exceeds the configured maximum depth of %d.',
                $path,
                $this->definition->maxRelationDepth,
            ));
        }

        return $segments;
    }

    /**
     * @param array<string,null|callable(QueryBuilder):void> $relations
     * @return array<int|string,string|callable(QueryBuilder):void>
     */
    private function relationRequestArray(array $relations): array
    {
        $request = [];
        foreach ($relations as $path => $constraint) {
            if ($constraint === null) {
                $request[] = $path;
            } else {
                $request[$path] = $constraint;
            }
        }

        return $request;
    }

    /** @return list<array<string,mixed>> */
    private function relationRows(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $rows = [];
        foreach ($value as $candidate) {
            $row = RepositorySupport::row($candidate);
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param array<int,int> $sizes
     * @param list<array<string,mixed>> $projected
     * @return list<array<string,mixed>>
     */
    private function restoreNestedRows(
        array $rows,
        string $name,
        bool $many,
        array $sizes,
        array $projected,
    ): array {
        $offset = 0;
        foreach ($rows as $index => &$row) {
            $size = $sizes[$index] ?? 0;
            $slice = array_slice($projected, $offset, $size);
            $row[$name] = $many ? $slice : ($slice[0] ?? null);
            $offset += $size;
        }
        unset($row);

        return $rows;
    }

    /** @return list<array<string,mixed>> */
    private function singleRelationRows(mixed $value): array
    {
        $row = RepositorySupport::row($value);

        return $row === null ? [] : [$row];
    }
}
