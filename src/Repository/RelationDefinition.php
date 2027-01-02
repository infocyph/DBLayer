<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Repository;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Query\QueryBuilder;
use InvalidArgumentException;

final readonly class RelationDefinition
{
    public const string BELONGS_TO = 'belongs_to';

    public const string BELONGS_TO_MANY = 'belongs_to_many';

    public const string HAS_MANY = 'has_many';

    public const string HAS_ONE = 'has_one';

    public const string HAS_ONE_THROUGH = 'has_one_through';

    public const string MORPH_MANY = 'morph_many';

    public const string MORPH_ONE = 'morph_one';

    public const string MORPH_TO = 'morph_to';

    public const string MORPH_TO_MANY = 'morph_to_many';

    /**
     * @param class-string<TableRepository>|null $related
     * @param list<string> $columns
     * @param null|callable(QueryBuilder):void $scope
     * @param list<string> $pivotColumns
     * @param array<string,class-string<TableRepository>> $morphMap
     * @param class-string<TableRepository>|null $through
     * @param null|callable(QueryBuilder):void $oneOfManyScope
     * @param array<string,'max'|'min'> $oneOfManyOrders
     * @param array<string,int|float|string|bool> $pivotFilters
     * @param array<string,'asc'|'desc'> $pivotOrder
     * @param list<string> $parentColumns
     * @param list<string> $relatedColumns
     * @throws \InvalidArgumentException
     */
    public function __construct(
        public string $type,
        public ?string $related,
        public string $parentKey,
        public string $relatedKey,
        public array $columns = ['*'],
        public ?string $pivotTable = null,
        public ?string $pivotParentKey = null,
        public ?string $pivotRelatedKey = null,
        public mixed $scope = null,
        public array $pivotColumns = [],
        public string $pivotAccessor = 'pivot',
        public ?string $morphTypeColumn = null,
        public ?string $morphIdColumn = null,
        public ?string $morphAlias = null,
        public array $morphMap = [],
        public ?string $through = null,
        public ?string $throughParentKey = null,
        public ?string $throughKey = null,
        public ?string $oneOfManyColumn = null,
        public ?string $oneOfManyAggregate = null,
        public mixed $oneOfManyScope = null,
        public array $oneOfManyOrders = [],
        public array $pivotFilters = [],
        public array $pivotOrder = [],
        public array $parentColumns = [],
        public array $relatedColumns = [],
    ) {
        foreach (array_keys($oneOfManyOrders) as $column) {
            if (trim($column) === '') {
                throw new InvalidArgumentException('Advanced one-of-many orders require non-empty columns mapped to max or min.');
            }
        }
    }

    /**
     * @internal
     * @param null|callable(QueryBuilder):void $constraint
     * @throws \Throwable
     */
    public function applyScopes(RepositoryQuery $query, ?callable $constraint = null): void
    {
        if ($this->scope !== null) {
            $query->apply($this->scope);
        }
        if ($constraint !== null) {
            $query->apply($constraint);
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    public function asPivot(string $accessor): self
    {
        $accessor = trim($accessor);
        if ($accessor === '') {
            throw new InvalidArgumentException('Pivot accessor must not be empty.');
        }

        return $this->copy(pivotAccessor: $accessor);
    }

    /**
     * @param callable(QueryBuilder):void $scope
     * @throws \InvalidArgumentException
     */
    public function constrain(callable $scope): self
    {
        return $this->copy(scope: $scope);
    }

    /**
     * @throws \InvalidArgumentException
     */
    public function latestOfMany(?string $column = null): self
    {
        return $this->ofMany($column, 'max');
    }

    /**
     * @param string|array<string,'max'|'min'>|null $column
     * @param string|callable(QueryBuilder):void $aggregate
     * @param null|callable(QueryBuilder):void $scope
     * @throws \InvalidArgumentException
     */
    public function ofMany(
        string|array|null $column = null,
        string|callable $aggregate = 'max',
        ?callable $scope = null,
    ): self {
        $type = $this->toOneType();

        return is_array($column)
            ? $this->advancedOfMany($type, $column, $aggregate, $scope)
            : $this->scalarOfMany($type, $column, $aggregate, $scope);
    }

    /**
     * @throws \InvalidArgumentException
     */
    public function oldestOfMany(?string $column = null): self
    {
        return $this->ofMany($column, 'min');
    }

    /**
     * @throws \InvalidArgumentException
     */
    public function one(): self
    {
        return $this->copy(type: $this->toOneType());
    }

    /**
     * @param non-empty-list<string> $parent
     * @param non-empty-list<string> $related
     * @throws InvalidArgumentException
     */
    public function onKeys(array $parent, array $related): self
    {
        if (!in_array($this->type, [self::BELONGS_TO, self::HAS_MANY, self::HAS_ONE], true)
            || $this->through !== null || $this->oneOfManyAggregate !== null
            || count($parent) !== count($related)) {
            throw new InvalidArgumentException('Composite relation keys require matching columns on a direct relation.');
        }

        return $this->copy(parentColumns: $parent, relatedColumns: $related);
    }

    /** @throws InvalidArgumentException */
    public function orderByPivot(string $column, string $direction = 'asc'): self
    {
        $direction = strtolower($direction);
        if ($this->pivotTable === null || !in_array($direction, ['asc', 'desc'], true)) {
            throw new InvalidArgumentException('Pivot ordering requires a pivot relation and asc or desc.');
        }

        return $this->copy(pivotOrder: array_replace($this->pivotOrder, [RepositorySupport::column($column) => $direction]));
    }

    /**
     * @internal
     * @return array<string,int|float|string|bool>
     * @throws InvalidArgumentException
     */
    public function pivotIdentity(): array
    {
        if ($this->type !== self::MORPH_TO_MANY) {
            return $this->pivotFilters;
        }

        $type = $this->morphTypeColumn ?? throw new InvalidArgumentException('Polymorphic pivot relation requires a type column.');
        $alias = $this->morphAlias ?? throw new InvalidArgumentException('Polymorphic pivot relation requires a morph alias.');

        return [$type => $alias] + $this->pivotFilters;
    }

    /**
     * @internal
     * @throws \Throwable
     */
    public function pivotQuery(Connection $connection, bool $ordered = false): QueryBuilder
    {
        $table = $this->pivotTable ?? throw new InvalidArgumentException('Many-to-many relation requires a pivot table.');
        $query = $connection->table($table);
        foreach ($this->pivotIdentity() as $column => $value) {
            $query->where(RepositorySupport::column($column), '=', $value);
        }
        if ($ordered) {
            foreach ($this->pivotOrder as $column => $direction) {
                $query->orderBy($column, $direction);
            }
        }

        return $query;
    }

    /**
     * @param list<string> $columns
     * @throws \InvalidArgumentException
     */
    public function select(array $columns): self
    {
        return $this->copy(columns: $columns);
    }

    /**
     * Fix a pivot column to an equality value for reads and mutations.
     *
     * @throws InvalidArgumentException
     */
    public function wherePivot(string $column, int|float|string|bool $value): self
    {
        if ($this->pivotTable === null) {
            throw new InvalidArgumentException('Pivot filters require a pivot relation.');
        }

        return $this->copy(pivotFilters: array_replace($this->pivotFilters, [RepositorySupport::column($column) => $value]));
    }

    /**
     * @param string|list<string> ...$columns
     * @throws \InvalidArgumentException
     */
    public function withPivot(string|array ...$columns): self
    {
        if ($this->pivotTable === null) {
            throw new InvalidArgumentException('Pivot columns require a many-to-many relation.');
        }

        $resolved = [];
        foreach ($columns as $columnGroup) {
            foreach (is_array($columnGroup) ? $columnGroup : [$columnGroup] as $column) {
                $column = trim($column);
                if ($column === '') {
                    throw new InvalidArgumentException('Pivot column names must not be empty.');
                }
                $resolved[$column] = true;
            }
        }

        return $this->copy(pivotColumns: array_keys($resolved));
    }

    /**
     * @param array<string,'max'|'min'> $criteria
     * @param string|callable(QueryBuilder):void $aggregate
     * @param null|callable(QueryBuilder):void $scope
     * @throws \InvalidArgumentException
     */
    private function advancedOfMany(string $type, array $criteria, string|callable $aggregate, ?callable $scope): self
    {
        if ($criteria === []) {
            throw new InvalidArgumentException('Advanced one-of-many criteria must not be empty.');
        }

        if (!is_string($aggregate)) {
            $scope = $aggregate;
        } elseif (strtolower(trim($aggregate)) !== 'max') {
            throw new InvalidArgumentException('Advanced one-of-many uses the second argument as an optional scope.');
        }

        $orders = $this->normalizeOrders($criteria);
        $firstColumn = array_key_first($orders);

        return $this->withOneOfMany($type, $firstColumn, $orders[$firstColumn], $scope, $orders);
    }

    /**
     * @param list<string>|null $columns
     * @param null|callable(QueryBuilder):void $scope
     * @param list<string>|null $pivotColumns
     * @param array<string,int|float|string|bool>|null $pivotFilters
     * @param array<string,'asc'|'desc'>|null $pivotOrder
     * @param list<string>|null $parentColumns
     * @param list<string>|null $relatedColumns
     * @throws \InvalidArgumentException
     */
    private function copy(
        ?string $type = null,
        ?array $columns = null,
        mixed $scope = null,
        ?array $pivotColumns = null,
        ?string $pivotAccessor = null,
        ?array $pivotFilters = null,
        ?array $pivotOrder = null,
        ?array $parentColumns = null,
        ?array $relatedColumns = null,
    ): self {
        return new self(
            $type ?? $this->type,
            $this->related,
            $this->parentKey,
            $this->relatedKey,
            $columns ?? $this->columns,
            $this->pivotTable,
            $this->pivotParentKey,
            $this->pivotRelatedKey,
            $scope ?? $this->scope,
            $pivotColumns ?? $this->pivotColumns,
            $pivotAccessor ?? $this->pivotAccessor,
            $this->morphTypeColumn,
            $this->morphIdColumn,
            $this->morphAlias,
            $this->morphMap,
            $this->through,
            $this->throughParentKey,
            $this->throughKey,
            $this->oneOfManyColumn,
            $this->oneOfManyAggregate,
            $this->oneOfManyScope,
            $this->oneOfManyOrders,
            $pivotFilters ?? $this->pivotFilters,
            $pivotOrder ?? $this->pivotOrder,
            $parentColumns ?? $this->parentColumns,
            $relatedColumns ?? $this->relatedColumns,
        );
    }

    /**
     * @param array<string,'max'|'min'> $criteria
     * @return non-empty-array<non-empty-string,'max'|'min'>
     * @throws \InvalidArgumentException
     */
    private function normalizeOrders(array $criteria): array
    {
        $orders = [];
        foreach ($criteria as $column => $aggregate) {
            $column = trim($column);
            if ($column === '') {
                throw new InvalidArgumentException('Advanced one-of-many criteria require non-empty columns mapped to max or min.');
            }
            $orders[$column] = $aggregate;
        }

        if ($orders === []) {
            throw new InvalidArgumentException('Advanced one-of-many criteria must not be empty.');
        }

        return $orders;
    }

    /**
     * @param null|callable(QueryBuilder):void $scope
     * @throws \InvalidArgumentException
     */
    private function scalarOfMany(string $type, ?string $column, string|callable $aggregate, ?callable $scope): self
    {
        if (!is_string($aggregate)) {
            throw new InvalidArgumentException('Scalar one-of-many definitions require max or min as the aggregate.');
        }

        $aggregate = strtolower(trim($aggregate));
        if (!in_array($aggregate, ['max', 'min'], true)) {
            throw new InvalidArgumentException('One-of-many aggregate must be max or min.');
        }

        if ($column !== null) {
            $column = trim($column);
            if ($column === '') {
                throw new InvalidArgumentException('One-of-many column must not be empty.');
            }
        }

        return $this->withOneOfMany(
            $type,
            $column,
            $aggregate,
            $scope,
            $column === null ? [] : [$column => $aggregate],
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    private function toOneType(): string
    {
        return match ($this->type) {
            self::HAS_MANY => self::HAS_ONE,
            self::MORPH_MANY => self::MORPH_ONE,
            self::HAS_ONE, self::MORPH_ONE => $this->type,
            default => throw new InvalidArgumentException(sprintf(
                'Relation type [%s] cannot be converted to a one-of-many relation.',
                $this->type,
            )),
        };
    }

    /**
     * @param null|callable(QueryBuilder):void $scope
     * @param array<string,'max'|'min'> $orders
     * @throws \InvalidArgumentException
     */
    private function withOneOfMany(
        string $type,
        ?string $column,
        string $aggregate,
        ?callable $scope,
        array $orders,
    ): self {
        return new self(
            $type,
            $this->related,
            $this->parentKey,
            $this->relatedKey,
            $this->columns,
            $this->pivotTable,
            $this->pivotParentKey,
            $this->pivotRelatedKey,
            $this->scope,
            $this->pivotColumns,
            $this->pivotAccessor,
            $this->morphTypeColumn,
            $this->morphIdColumn,
            $this->morphAlias,
            $this->morphMap,
            $this->through,
            $this->throughParentKey,
            $this->throughKey,
            $column,
            $aggregate,
            $scope,
            $orders,
            $this->pivotFilters,
            $this->pivotOrder,
            $this->parentColumns,
            $this->relatedColumns,
        );
    }
}
