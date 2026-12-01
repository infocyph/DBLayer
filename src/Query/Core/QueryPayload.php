<?php

// src/Query/Core/QueryPayload.php

declare(strict_types=1);

namespace Infocyph\DBLayer\Query\Core;

use Infocyph\DBLayer\Query\Expression;
use Infocyph\DBLayer\Query\JoinClause;
use LogicException;
use Stringable;

/**
 * Immutable query payload (AST-ish).
 *
 * Everything the driver/compiler needs to turn a structured query into SQL.
 */
final readonly class QueryPayload
{
    /** @var array<string,string> */
    private const array COMPARISON_OPERATORS = [
        '=' => '=',
        '!=' => '!=',
        '<>' => '<>',
        '<' => '<',
        '>' => '>',
        '<=' => '<=',
        '>=' => '>=',
        '<=>' => '<=>',
        'like' => 'like',
        'not like' => 'not like',
        'ilike' => 'ilike',
        'not ilike' => 'not ilike',
        'regexp' => 'regexp',
        'not regexp' => 'not regexp',
        'rlike' => 'rlike',
        'not rlike' => 'not rlike',
        '~' => '~',
        '~*' => '~*',
        '!~' => '!~',
        '!~*' => '!~*',
        'similar to' => 'similar to',
        'not similar to' => 'not similar to',
        'is' => 'is',
        'is not' => 'is not',
        'between' => 'between',
        'not between' => 'not between',
        'in' => 'in',
        'not in' => 'not in',
    ];

    /** @var array{function:string,column:string}|null */
    public ?array $aggregate;

    /** @var list<mixed> */
    public array $bindings;

    /** @var list<string|Expression|WindowExpression> */
    public array $columns;

    public bool $containsRawFragments;

    /** @var list<array{name:string,query:string|QueryPayload,recursive:bool}> */
    public array $ctes;

    /** @var list<string> */
    public array $groups;

    /** @var list<array<string,mixed>> */
    public array $havings;

    /**
     * @internal
     * @var list<array<string,mixed>>
     */
    public array $havingSyntax;

    /** @var list<array<string,mixed>> */
    public array $insertRows;

    /** @var list<array<string,mixed>|object> */
    public array $joins;

    /** @var list<array{column:string,direction:string}> */
    public array $orders;

    /** @var list<string> */
    public array $returning;

    /** @var list<array{query:QueryPayload,all:bool}> */
    public array $unions;

    /** @var list<string> */
    public array $uniqueBy;

    /** @var array<string,mixed> */
    public array $updateValues;

    /** @var list<string> */
    public array $upsertUpdate;

    /** @var list<array<string,mixed>> */
    public array $wheres;

    /**
     * @internal
     * @var list<array<string,mixed>>
     */
    public array $whereSyntax;

    /** @var array<int,array<string,mixed>> */
    private array $havingValues;

    /** @var array<int,array<string,mixed>> */
    private array $whereValues;

    /**
     * @param list<string|Expression|WindowExpression> $columns
     * @param list<array<string,mixed>> $wheres
     * @param list<array<string,mixed>|object> $joins JoinClause-like arrays or objects
     * @param list<string> $groups
     * @param list<array<string,mixed>> $havings
     * @param list<array{column:string,direction:string}> $orders
     * @param list<array{query:QueryPayload,all:bool}> $unions
     * @param array{function:string,column:string}|null $aggregate
     * @param list<mixed> $bindings
     * @param list<array<string,mixed>> $insertRows
     * @param array<string,mixed> $updateValues
     * @param bool $containsRawFragments Whether validated developer-owned SQL fragments are present
     * @param list<array{name:string,query:string|QueryPayload,recursive:bool}> $ctes
     * @param list<string> $uniqueBy
     * @param list<string> $upsertUpdate
     * @param list<string> $returning
     * @param array<int,array<string,mixed>>|null $whereValues Internal separated WHERE data; null accepts legacy rows.
     * @param array<int,array<string,mixed>>|null $havingValues Internal separated HAVING data; null accepts legacy rows.
     * @throws LogicException
     */
    public function __construct(
        public QueryType $type,
        public ?string $table,
        array $columns,
        array $wheres,
        array $joins,
        array $groups,
        array $havings,
        array $orders,
        public ?int $limit,
        public ?int $offset,
        array $unions,
        public ?string $lock,
        ?array $aggregate,
        array $bindings,
        array $insertRows = [],
        array $updateValues = [],
        bool $containsRawFragments = false,
        public bool $distinct = false,
        array $ctes = [],
        public ?string $tableAlias = null,
        public ?self $sourceQuery = null,
        public string $insertMode = 'insert',
        array $uniqueBy = [],
        array $upsertUpdate = [],
        array $returning = [],
        ?array $whereValues = null,
        ?array $havingValues = null,
    ) {
        $this->columns = self::normalizeColumns($columns);
        $wheres = self::normalizeAssocRows($wheres);
        $this->whereSyntax = $whereValues === null ? self::predicateSyntax($wheres) : $wheres;
        $this->whereValues = $whereValues ?? self::predicateData($wheres);
        $this->wheres = $whereValues === null ? $wheres : self::checkedPredicateSnapshots($wheres, $whereValues);
        $this->joins = self::normalizeJoins($joins);
        $this->groups = self::normalizeStringList($groups);
        $havings = self::normalizeAssocRows($havings);
        $this->havingSyntax = $havingValues === null ? self::predicateSyntax($havings) : $havings;
        $this->havingValues = $havingValues ?? self::predicateData($havings);
        $this->havings = $havingValues === null ? $havings : self::checkedPredicateSnapshots($havings, $havingValues);
        $this->orders = self::normalizeOrders($orders);
        $this->unions = self::normalizeUnions($unions);
        $this->aggregate = self::normalizeAggregate($aggregate);
        $this->bindings = self::normalizeMixedList($bindings);
        $this->insertRows = self::normalizeInsertRows($insertRows);
        $this->updateValues = self::normalizeStringKeyMap($updateValues);
        $this->ctes = self::normalizeCtes($ctes);
        $this->uniqueBy = self::normalizeStringList($uniqueBy);
        $this->upsertUpdate = self::normalizeStringList($upsertUpdate);
        $this->returning = self::normalizeStringList($returning);

        if ($tableAlias !== null && trim($tableAlias) === '') {
            throw new LogicException('QueryPayload tableAlias must be null or non-empty.');
        }

        if ($sourceQuery !== null && $tableAlias === null) {
            throw new LogicException('QueryPayload structured source requires tableAlias.');
        }

        if (!in_array($insertMode, ['insert', 'ignore', 'upsert'], true)) {
            throw new LogicException("Unsupported QueryPayload insert mode [{$insertMode}].");
        }

        $this->containsRawFragments = $containsRawFragments || QueryRawProvenance::contains(
            $this->columns,
            $this->wheres,
            $this->joins,
            $this->havings,
            $this->unions,
            $this->ctes,
            $sourceQuery,
        );
    }

    /**
     * Return a fixed SQL token for a supported, normalized comparison operator.
     *
     * @internal
     */
    public static function comparisonOperator(string $operator): ?string
    {
        return self::COMPARISON_OPERATORS[$operator] ?? null;
    }

    /**
     * Rehydrate the public component snapshot; only bound-data keys may be replaced.
     *
     * @internal
     * @param list<array<string,mixed>> $syntax
     * @param array<int,array<string,mixed>> $data
     * @return list<array<string,mixed>>
     */
    public static function predicateSnapshots(array $syntax, array $data): array
    {
        if ($data === []) {
            return $syntax;
        }

        $rows = [];
        foreach ($syntax as $index => $row) {
            $rows[] = isset($data[$index])
                ? array_replace($row, array_intersect_key($data[$index], ['value' => true, 'values' => true]))
                : $row;
        }

        return $rows;
    }

    /**
     * Lightweight clone with overridden pieces.
     *
     * @param array{
     *   type?:QueryType,
     *   table?:?string,
     *   columns?:list<string|Expression|WindowExpression>,
     *   wheres?:list<array<string,mixed>>,
     *   joins?:list<array<string,mixed>|object>,
     *   groups?:list<string>,
     *   havings?:list<array<string,mixed>>,
     *   orders?:list<array{column:string,direction:string}>,
     *   limit?:?int,
     *   offset?:?int,
     *   unions?:list<array{query:QueryPayload,all:bool}>,
     *   lock?:?string,
     *   aggregate?:array{function:string,column:string}|null,
     *   bindings?:list<mixed>,
     *   insertRows?:list<array<string,mixed>>,
     *   updateValues?:array<string,mixed>,
     *   containsRawFragments?:bool,
     *   distinct?:bool,
     *   ctes?:list<array{name:string,query:string|QueryPayload,recursive:bool}>,
     *   tableAlias?:?string,
     *   sourceQuery?:?QueryPayload,
     *   insertMode?:mixed,
     *   uniqueBy?:list<string>,
     *   upsertUpdate?:list<string>,
     *   returning?:list<string>
     * } $overrides
     * @throws LogicException
     */
    public function with(array $overrides): self
    {
        return new self(
            $overrides['type'] ?? $this->type,
            array_key_exists('table', $overrides) ? $overrides['table'] : $this->table,
            $overrides['columns'] ?? $this->columns,
            $overrides['wheres'] ?? $this->whereSyntax,
            $overrides['joins'] ?? $this->joins,
            $overrides['groups'] ?? $this->groups,
            $overrides['havings'] ?? $this->havingSyntax,
            $overrides['orders'] ?? $this->orders,
            array_key_exists('limit', $overrides) ? $overrides['limit'] : $this->limit,
            array_key_exists('offset', $overrides) ? $overrides['offset'] : $this->offset,
            $overrides['unions'] ?? $this->unions,
            array_key_exists('lock', $overrides) ? $overrides['lock'] : $this->lock,
            array_key_exists('aggregate', $overrides) ? $overrides['aggregate'] : $this->aggregate,
            $overrides['bindings'] ?? $this->bindings,
            $overrides['insertRows'] ?? $this->insertRows,
            $overrides['updateValues'] ?? $this->updateValues,
            $overrides['containsRawFragments'] ?? $this->containsRawFragments,
            $overrides['distinct'] ?? $this->distinct,
            $overrides['ctes'] ?? $this->ctes,
            array_key_exists('tableAlias', $overrides) ? $overrides['tableAlias'] : $this->tableAlias,
            array_key_exists('sourceQuery', $overrides) ? $overrides['sourceQuery'] : $this->sourceQuery,
            self::normalizeInsertMode($overrides['insertMode'] ?? $this->insertMode),
            $overrides['uniqueBy'] ?? $this->uniqueBy,
            $overrides['upsertUpdate'] ?? $this->upsertUpdate,
            $overrides['returning'] ?? $this->returning,
            isset($overrides['wheres']) ? null : $this->whereValues,
            isset($overrides['havings']) ? null : $this->havingValues,
        );
    }

    /**
     * @param array<int|string,mixed> $values
     * @throws LogicException
     */
    private static function assertList(array $values, string $component): void
    {
        if (!array_is_list($values)) {
            throw new LogicException("QueryPayload {$component} must be a list.");
        }
    }

    /**
     * @param array<int|string,mixed> $values
     * @phpstan-assert array<string,mixed> $values
     * @psalm-assert array<string,mixed> $values
     * @throws LogicException
     */
    private static function assertStringKeys(array $values): void
    {
        foreach (array_keys($values) as $key) {
            if (!is_string($key)) {
                throw new LogicException('QueryPayload associative components must use string keys.');
            }
        }
    }

    /**
     * Validate internal data independently of SQL syntax, then restore public snapshots.
     *
     * @param list<array<string,mixed>> $syntax
     * @param array<int,array<string,mixed>> $data
     * @return list<array<string,mixed>>
     * @throws LogicException
     */
    private static function checkedPredicateSnapshots(array $syntax, array $data): array
    {
        if (array_diff_key($data, $syntax) !== []) {
            throw new LogicException('QueryPayload predicate data does not match its syntax shape.');
        }

        foreach ($syntax as $index => $row) {
            $shape = [];
            foreach ($data[$index] ?? [] as $key => $value) {
                $shape[$key] = self::predicateShape($key, $value);
            }
            if (array_intersect_key($row, ['value' => true, 'values' => true]) !== $shape) {
                throw new LogicException('QueryPayload predicate data does not match its syntax shape.');
            }
        }

        return self::predicateSnapshots($syntax, $data);
    }

    /**
     * @return array{function:string,column:string}|null
     * @throws LogicException
     */
    private static function normalizeAggregate(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        if (!is_array($value)) {
            throw new LogicException('QueryPayload aggregate must be an array or null.');
        }

        $function = $value['function'] ?? null;
        $column = $value['column'] ?? null;

        if (!is_string($function) || !is_string($column)) {
            throw new LogicException('QueryPayload aggregate must contain string function and column values.');
        }
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', trim($function)) !== 1) {
            throw new LogicException('QueryPayload aggregate function must be a plain SQL function identifier.');
        }

        return [
            'function' => $function,
            'column' => $column,
        ];
    }

    /**
     * @param array<int|string,mixed> $values
     * @return list<array<string,mixed>>
     * @throws LogicException
     * @psalm-taint-specialize
     */
    private static function normalizeAssocRows(array $values): array
    {
        if (!array_is_list($values)) {
            throw new LogicException('QueryPayload row components must be a list.');
        }

        foreach ($values as $value) {
            if (!is_array($value)) {
                throw new LogicException('QueryPayload row components must be associative arrays.');
            }

            self::assertStringKeys($value);
        }

        // The outer list and every inner string-keyed row have been checked.
        /** @var list<array<string,mixed>> $values */
        return $values;
    }

    /**
     * @param array<int|string,mixed> $values
     * @return list<string|Expression|WindowExpression>
     * @throws LogicException
     */
    private static function normalizeColumns(array $values): array
    {
        self::assertList($values, 'columns');
        $normalized = [];

        foreach ($values as $value) {
            if (!is_string($value) && !$value instanceof Expression && !$value instanceof WindowExpression) {
                throw new LogicException('QueryPayload columns must be strings, Expression, or WindowExpression objects.');
            }
            if (is_string($value) && trim($value) === '') {
                throw new LogicException('QueryPayload columns must not be empty.');
            }

            $normalized[] = $value;
        }

        return $normalized;
    }

    /**
     * @param array<array-key,mixed> $value
     * @return array{name:string,query:string|QueryPayload,recursive:bool}
     * @throws LogicException
     */
    private static function normalizeCte(array $value): array
    {
        $name = $value['name'] ?? null;
        $query = $value['query'] ?? null;
        if (!is_string($name) || (!is_string($query) && !$query instanceof self)) {
            throw new LogicException('QueryPayload CTEs require a name and structured or raw query.');
        }
        if (trim($name) === '' || (is_string($query) && trim($query) === '')) {
            throw new LogicException('QueryPayload CTE names and raw queries must not be empty.');
        }
        $recursive = $value['recursive'] ?? false;
        if (!is_bool($recursive)) {
            throw new LogicException('QueryPayload CTE recursive flag must be boolean.');
        }

        return ['name' => $name, 'query' => $query, 'recursive' => $recursive];
    }

    /**
     * @param array<int|string,mixed> $values
     * @return list<array{name:string,query:string|QueryPayload,recursive:bool}>
     * @throws LogicException
     */
    private static function normalizeCtes(array $values): array
    {
        self::assertList($values, 'CTEs');
        $normalized = [];

        foreach ($values as $value) {
            if (!is_array($value)) {
                throw new LogicException('QueryPayload CTEs must be arrays.');
            }

            $normalized[] = self::normalizeCte($value);
        }

        return $normalized;
    }

    /** @throws LogicException */
    private static function normalizeInsertMode(mixed $value): string
    {
        if (!is_string($value)) {
            throw new LogicException('QueryPayload insertMode must be a string.');
        }

        return $value;
    }

    /**
     * @param array<int|string,mixed> $values
     * @return list<array<string,mixed>>
     * @throws LogicException
     * @psalm-taint-specialize
     */
    private static function normalizeInsertRows(array $values): array
    {
        self::assertList($values, 'insert rows');
        $normalized = [];

        foreach ($values as $value) {
            if (!is_array($value)) {
                throw new LogicException('QueryPayload insert rows must be associative arrays.');
            }

            $normalized[] = self::normalizeStringKeyMap($value);
        }

        return $normalized;
    }

    /**
     * @param array<int|string,mixed> $values
     * @return list<array<string,mixed>|object>
     * @throws LogicException
     * @psalm-taint-specialize
     */
    private static function normalizeJoins(array $values): array
    {
        self::assertList($values, 'joins');
        $normalized = [];

        foreach ($values as $value) {
            if ($value instanceof JoinClause || $value instanceof Stringable) {
                $normalized[] = $value;

                continue;
            }

            if (!is_array($value)) {
                throw new LogicException('QueryPayload joins must be arrays, JoinClause, or Stringable objects.');
            }

            $normalized[] = self::normalizeStringKeyMap($value);
        }

        return $normalized;
    }

    /**
     * @param array<int|string,mixed> $values
     * @return list<mixed>
     * @throws LogicException
     * @psalm-taint-specialize
     */
    private static function normalizeMixedList(array $values): array
    {
        if (!array_is_list($values)) {
            throw new LogicException('QueryPayload bindings must be a list.');
        }

        return $values;
    }

    /**
     * @param array<int|string,mixed> $values
     * @return list<array{column:string,direction:string}>
     * @throws LogicException
     */
    private static function normalizeOrders(array $values): array
    {
        self::assertList($values, 'orders');
        $normalized = [];

        foreach ($values as $value) {
            if (!is_array($value)) {
                throw new LogicException('QueryPayload orders must be arrays.');
            }

            $column = $value['column'] ?? null;
            $direction = $value['direction'] ?? null;

            if (!is_string($column) || !is_string($direction)) {
                throw new LogicException('QueryPayload orders require string column and direction values.');
            }
            if (trim($column) === '' || !in_array(strtolower($direction), ['asc', 'desc'], true)) {
                throw new LogicException('QueryPayload orders require a non-empty column and ASC/DESC direction.');
            }

            $normalized[] = [
                'column' => $column,
                'direction' => $direction,
            ];
        }

        return $normalized;
    }

    /**
     * @param array<int|string,mixed> $values
     * @return array<string,mixed>
     * @throws LogicException
     * @psalm-taint-specialize
     */
    private static function normalizeStringKeyMap(array $values): array
    {
        self::assertStringKeys($values);

        return $values;
    }

    /**
     * @param array<int|string,mixed> $values
     * @return list<string>
     * @throws LogicException
     */
    private static function normalizeStringList(array $values): array
    {
        self::assertList($values, 'string-list components');
        $normalized = [];

        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new LogicException('QueryPayload string-list components must contain only strings.');
            }

            if (trim($value) === '') {
                throw new LogicException('QueryPayload string-list components must not be empty.');
            }

            $normalized[] = $value;
        }

        return $normalized;
    }

    /**
     * @param array<int|string,mixed> $values
     * @return list<array{query:QueryPayload,all:bool}>
     * @throws LogicException
     */
    private static function normalizeUnions(array $values): array
    {
        self::assertList($values, 'unions');
        $normalized = [];

        foreach ($values as $value) {
            if (!is_array($value)) {
                throw new LogicException('QueryPayload unions must be arrays.');
            }

            $query = $value['query'] ?? null;
            $all = $value['all'] ?? false;

            if (!$query instanceof self || !is_bool($all)) {
                throw new LogicException('QueryPayload unions require a QueryPayload and boolean all flag.');
            }

            $normalized[] = [
                'query' => $query,
                'all' => $all,
            ];
        }

        return $normalized;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private static function predicateData(array $rows): array
    {
        $data = [];
        foreach ($rows as $index => $row) {
            $bound = array_intersect_key($row, ['value' => true, 'values' => true]);
            if ($bound !== []) {
                $data[$index] = $bound;
            }
        }

        return $data;
    }

    private static function predicateShape(string $key, mixed $value): ?int
    {
        return $key === 'values' && is_array($value) ? count($value) : null;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private static function predicateSyntax(array $rows): array
    {
        $syntax = [];
        foreach ($rows as $row) {
            foreach (array_intersect_key($row, ['value' => true, 'values' => true]) as $key => $value) {
                $row[$key] = self::predicateShape($key, $value);
            }
            $syntax[] = $row;
        }

        return $syntax;
    }
}
