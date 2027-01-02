<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Driver;

use Infocyph\DBLayer\Driver\Concerns\CompilesJoins;
use Infocyph\DBLayer\Driver\Concerns\CompilesPayload;
use Infocyph\DBLayer\Driver\Concerns\CompilesWhereClauses;
use Infocyph\DBLayer\Driver\Contracts\QueryCompilerInterface;
use Infocyph\DBLayer\Driver\Support\MutationCompiler;
use Infocyph\DBLayer\Driver\Support\TablePrefixMapper;
use Infocyph\DBLayer\Query\Core\CompiledQuery;
use Infocyph\DBLayer\Query\Core\QueryPayload;
use Infocyph\DBLayer\Query\Core\WindowExpression;
use Infocyph\DBLayer\Query\Expression;
use LogicException;

abstract class AbstractSqlCompiler implements QueryCompilerInterface
{
    use CompilesJoins;
    use CompilesPayload;
    use CompilesWhereClauses;

    /** @var array<string,true> */
    private array $logicalTables = [];

    private string $tablePrefix = '';

    /** @var array<string,true> */
    private array $virtualTables = [];

    abstract protected function wrapIdentifier(string $identifier): string;

    /**
     * @throws LogicException
     */
    #[\Override]
    public function compile(QueryPayload $payload): CompiledQuery
    {
        if ($this->tablePrefix === '') {
            return $this->compilePayload($payload);
        }

        try {
            foreach ($payload->ctes as $cte) {
                $this->virtualTables[$cte['name']] = true;
            }
            $this->logicalTables = array_diff_key(
                TablePrefixMapper::logicalTables($payload, $this->tablePrefix),
                $this->virtualTables,
            );

            return $this->compilePayload($payload);
        } finally {
            $this->logicalTables = [];
            $this->virtualTables = [];
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    #[\Override]
    public function setTablePrefix(string $prefix): void
    {
        $this->tablePrefix = TablePrefixMapper::validatedPrefix($prefix);
    }

    /**
     * @param list<string> $uniqueBy
     * @throws \LogicException
     */
    protected function compileClaim(string $insertSql, array $uniqueBy): string
    {
        throw new LogicException('Atomic claims are not supported by this SQL compiler.');
    }

    protected function compileCtePrefix(bool $recursive): string
    {
        return $recursive ? 'WITH RECURSIVE' : 'WITH';
    }

    /**
     * @throws LogicException
     */
    protected function compileCtes(QueryPayload $payload): string
    {
        $recursive = false;
        $parts = [];
        foreach ($payload->ctes as $cte) {
            $recursive = $recursive || $cte['recursive'];
            $query = $cte['query'];
            $sql = $query instanceof QueryPayload ? $this->compileChildPayload($query) : $query;
            $parts[] = $this->wrapIdentifier($cte['name']) . ' AS (' . $sql . ')';
        }

        return $this->compileCtePrefix($recursive) . ' ' . implode(', ', $parts);
    }

    /**
     * @throws \LogicException
     */
    protected function compileDelete(QueryPayload $payload): string
    {
        $sql = 'DELETE FROM ' . $this->wrapTableIdentifier($this->requireMutationTable($payload));
        $where = $this->compileWheres($payload);

        return $where === '' ? $sql : $sql . ' WHERE ' . $where;
    }

    /** @throws LogicException */
    protected function compileFrom(QueryPayload $payload): string
    {
        if ($payload->rawSource !== null) {
            $alias = $payload->tableAlias ?? throw new LogicException('A raw FROM source requires an alias.');

            return 'FROM (' . $payload->rawSource . ') AS ' . $this->wrapIdentifier(QueryPayload::validatedIdentifier($alias));
        }
        if ($payload->sourceQuery !== null) {
            $alias = $payload->tableAlias ?? throw new LogicException('A derived FROM source requires an alias.');

            return 'FROM (' . $this->compileChildPayload($payload->sourceQuery) . ') AS ' . $this->wrapIdentifier($alias);
        }
        if ($payload->table === null || $payload->table === '') {
            return '';
        }
        $sql = 'FROM ' . $this->wrapTableIdentifier($payload->table);
        if ($payload->tableAlias !== null) {
            $sql .= ' AS ' . $this->wrapIdentifier($payload->tableAlias);
        }

        return $sql;
    }

    protected function compileGroupBy(QueryPayload $payload): string
    {
        if ($payload->groups === []) {
            return '';
        }

        return 'GROUP BY ' . implode(', ', array_map($this->wrapColumnIdentifier(...), $payload->groups));
    }

    /**
     * @throws \LogicException
     */
    protected function compileHavings(QueryPayload $payload): string
    {
        if ($payload->havings === []) {
            return '';
        }
        $segments = [];
        $first = true;
        foreach ($payload->havings as $having) {
            $column = $this->arrayString($having, 'column');
            $operator = $this->compileComparisonOperator($this->stringValue($having['operator'] ?? '=', '='));
            $boolean = strtolower($this->arrayString($having, 'boolean', 'and')) === 'or' ? 'OR' : 'AND';
            if ($column === '') {
                throw new LogicException('HAVING clauses require a non-empty column.');
            }
            $segment = sprintf('%s %s ?', $this->wrapPredicateIdentifier($column), $operator);
            $segments[] = $first ? $segment : $boolean . ' ' . $segment;
            $first = false;
        }

        return implode(' ', $segments);
    }

    /**
     * @return array{0:string,1:list<mixed>}
     * @throws \LogicException
     */
    protected function compileInsert(QueryPayload $payload): array
    {
        [$sql, $bindings] = MutationCompiler::compileInsert(
            TablePrefixMapper::physicalTable($this->requireTable($payload), $this->tablePrefix),
            $payload->insertRows,
            fn(string $identifier): string => $this->wrapIdentifier($identifier),
        );
        $sql = match ($payload->insertMode) {
            'claim', 'claim-any' => $this->compileClaim($sql, MutationCompiler::claimTarget($payload)),
            'insert' => $sql,
            'ignore' => $this->compileInsertIgnore($sql),
            'upsert' => $this->compileUpsert($sql, $payload->uniqueBy, $payload->upsertUpdate),
            default => throw new LogicException("Unsupported INSERT mode [{$payload->insertMode}]."),
        };
        if ($payload->returning !== []) {
            $sql = $this->compileReturning($sql, $payload->returning);
        }

        return [$sql, $bindings];
    }

    /**
     * @throws \LogicException
     */
    protected function compileInsertIgnore(string $insertSql): string
    {
        throw new LogicException('INSERT IGNORE is not supported by this SQL compiler.');
    }

    protected function compileLimitOffset(QueryPayload $payload): string
    {
        $limit = $payload->limit;
        $offset = $payload->offset;
        if ($limit === null && $offset === null) {
            return '';
        }
        $sql = $limit !== null ? 'LIMIT ' . $limit : '';
        if ($offset !== null) {
            $sql .= ($sql === '' ? '' : ' ') . 'OFFSET ' . $offset;
        }

        return $sql;
    }

    protected function compileLock(string $lock): string
    {
        return $lock === 'update' ? 'FOR UPDATE' : 'LOCK IN SHARE MODE';
    }

    protected function compileOrderBy(QueryPayload $payload): string
    {
        if ($payload->orders === []) {
            return '';
        }
        $segments = [];
        foreach ($payload->orders as $order) {
            $segments[] = sprintf('%s %s', $this->wrapColumnIdentifier($order['column']), strtoupper($order['direction']));
        }

        return 'ORDER BY ' . implode(', ', $segments);
    }

    /**
     * @param list<string> $returning
     * @throws \LogicException
     */
    protected function compileReturning(string $sql, array $returning): string
    {
        throw new LogicException('RETURNING is not supported by this SQL compiler.');
    }

    /**
     * @throws \LogicException
     */
    protected function compileSelect(QueryPayload $payload): string
    {
        $sql = implode(' ', array_filter([
            $this->compileSelectList($payload), $this->compileFrom($payload), $this->compileJoins($payload),
            $this->prefixClause('WHERE', $this->compileWheres($payload)), $this->compileGroupBy($payload),
            $this->prefixClause('HAVING', $this->compileHavings($payload)), $this->compileOrderBy($payload),
            $this->compileLimitOffset($payload),
        ]));
        foreach ($payload->unions as $union) {
            $sql .= $union['all'] ? ' UNION ALL ' : ' UNION ';
            $sql .= $this->compileChildPayload($union['query']);
        }
        if ($payload->lock !== null) {
            $lock = $this->compileLock($payload->lock);
            if ($lock !== '') {
                $sql .= ' ' . $lock;
            }
        }
        if ($payload->ctes !== []) {
            $sql = $this->compileCtes($payload) . ' ' . $sql;
        }

        return $sql;
    }

    protected function compileSelectList(QueryPayload $payload): string
    {
        if ($payload->aggregate !== null) {
            $function = strtoupper($payload->aggregate['function']);
            $column = $payload->aggregate['column'];
            $columnSql = $column === '*' ? '*' : $this->wrapColumnIdentifier($column);

            return sprintf('SELECT %s(%s) AS aggregate', $function, $columnSql);
        }
        if ($payload->columns === []) {
            return 'SELECT *';
        }
        if ($payload->columns === ['*']) {
            return $payload->distinct ? 'SELECT DISTINCT *' : 'SELECT *';
        }
        $parts = array_map($this->compileSelectColumn(...), $payload->columns);

        return ($payload->distinct ? 'SELECT DISTINCT ' : 'SELECT ') . implode(', ', $parts);
    }

    /**
     * @throws \LogicException
     */
    protected function compileTruncate(QueryPayload $payload): string
    {
        return $this->truncateStatementForTable($this->wrapTableIdentifier($this->requireTable($payload)));
    }

    /**
     * @return array{0:string,1:list<mixed>}
     * @throws \LogicException
     */
    protected function compileUpdate(QueryPayload $payload): array
    {
        [$sql, $bindings] = MutationCompiler::compileUpdate(
            TablePrefixMapper::physicalTable($this->requireMutationTable($payload), $this->tablePrefix),
            $payload->updateValues,
            $payload->bindings,
            fn(string $identifier): string => $this->wrapIdentifier($identifier),
        );
        $where = $this->compileWheres($payload);
        if ($where !== '') {
            $sql .= ' WHERE ' . $where;
        }

        return [$sql, $bindings];
    }

    /**
     * @param list<string> $uniqueBy
     * @param list<string> $update
     * @throws \LogicException
     */
    protected function compileUpsert(string $insertSql, array $uniqueBy, array $update): string
    {
        throw new LogicException('UPSERT is not supported by this SQL compiler.');
    }

    protected function expressionToSql(Expression $expression): string
    {
        return $expression->getValue();
    }

    /**
     * @throws \LogicException
     */
    protected function requireTable(QueryPayload $payload): string
    {
        $table = trim((string) $payload->table);
        if ($table === '') {
            throw new LogicException(sprintf('Payload for %s requires a non-empty table name.', $payload->type->value));
        }

        return $table;
    }

    protected function truncateStatementForTable(string $wrappedTable): string
    {
        return 'TRUNCATE TABLE ' . $wrappedTable;
    }

    protected function wrapDelimitedIdentifier(string $identifier, string $quote): string
    {
        $identifier = trim($identifier);
        if ($identifier === '' || $identifier === '*') {
            return $identifier;
        }
        if (str_contains($identifier, '(') || str_contains($identifier, ' ')) {
            return $identifier;
        }

        if (!str_contains($identifier, '.')) {
            return $quote . str_replace($quote, $quote . $quote, $identifier) . $quote;
        }

        return implode('.', array_map(
            static fn(string $part): string => $part === '*' ? '*' : $quote . str_replace($quote, $quote . $quote, $part) . $quote,
            explode('.', $identifier),
        ));
    }

    /**
     * @param array<array-key,mixed> $data
     * @psalm-taint-specialize
     */
    private function arrayString(array $data, string $key, string $default = ''): string
    {
        return array_key_exists($key, $data) ? $this->stringValue($data[$key], $default) : $default;
    }

    /**
     * @throws \LogicException
     */
    private function compileComparisonOperator(string $operator): string
    {
        return QueryPayload::comparisonOperator($operator)
            ?? throw new LogicException('Unsupported structured comparison operator.');
    }

    private function compileSelectColumn(string|Expression|WindowExpression $column): string
    {
        if ($column instanceof WindowExpression) {
            return $this->compileWindowExpression($column);
        }
        if ($column instanceof Expression) {
            return $this->expressionToSql($column);
        }

        return $column === '*' || str_contains($column, '(') ? $column : $this->wrapColumnIdentifier($column);
    }

    private function compileWindowExpression(WindowExpression $window): string
    {
        $function = $window->function instanceof Expression ? $this->expressionToSql($window->function) : $window->function;
        $clauses = [];
        if ($window->partitionBy !== []) {
            $clauses[] = 'PARTITION BY ' . implode(', ', array_map($this->wrapColumnIdentifier(...), $window->partitionBy));
        }
        if ($window->orderBy !== []) {
            $orders = array_map(
                fn(array $order): string => sprintf('%s %s', $this->wrapColumnIdentifier($order['column']), strtoupper($order['direction'])),
                $window->orderBy,
            );
            $clauses[] = 'ORDER BY ' . implode(', ', $orders);
        }

        return sprintf('%s OVER (%s) AS %s', $function, implode(' ', $clauses), $this->wrapIdentifier($window->alias));
    }

    private function prefixClause(string $keyword, string $clause): string
    {
        return $clause === '' ? '' : $keyword . ' ' . $clause;
    }

    /** @throws LogicException */
    private function requireMutationTable(QueryPayload $payload): string
    {
        if (
            $payload->joins !== []
            || $payload->ctes !== []
            || $payload->unions !== []
            || $payload->groups !== []
            || $payload->havings !== []
            || $payload->limit !== null
            || $payload->offset !== null
            || $payload->tableAlias !== null
            || $payload->sourceQuery !== null
            || $payload->rawSource !== null
            || $payload->lock !== null
        ) {
            throw new LogicException('Structured UPDATE and DELETE accept a single unaliased table with optional WHERE predicates.');
        }

        return $this->requireTable($payload);
    }

    /** @psalm-taint-specialize */
    private function stringValue(mixed $value, string $default = ''): string
    {
        if (is_string($value)) {
            return $value;
        }

        return (is_int($value) || is_float($value) || is_bool($value)) ? (string) $value : $default;
    }

    private function wrapColumnIdentifier(string $identifier): string
    {
        $identifier = trim($identifier);
        if ($identifier === '' || $identifier === '*' || str_contains($identifier, '(')) {
            return $identifier;
        }
        if (preg_match('/^([^\s]+)\s+(?:as\s+)?([A-Za-z_][A-Za-z0-9_]*)$/iD', $identifier, $matches) === 1) {
            return sprintf('%s AS %s', $this->wrapColumnIdentifier($matches[1]), $this->wrapIdentifier($matches[2]));
        }
        if ($this->tablePrefix === '') {
            return $this->wrapIdentifier($identifier);
        }
        $parts = explode('.', $identifier);
        if (count($parts) > 1 && isset($this->logicalTables[$parts[0]])) {
            $parts[0] = TablePrefixMapper::physicalTable($parts[0], $this->tablePrefix);
        }

        return $this->wrapIdentifier(implode('.', $parts));
    }

    /** @throws \LogicException */
    private function wrapPredicateIdentifier(string $identifier): string
    {
        return $this->wrapColumnIdentifier(QueryPayload::validatedIdentifier($identifier));
    }

    /** @throws LogicException */
    private function wrapTableIdentifier(string $table): string
    {
        $table = QueryPayload::validatedIdentifier(trim($table));
        $physical = isset($this->virtualTables[$table]) ? $table : TablePrefixMapper::physicalTable($table, $this->tablePrefix);
        if ($physical !== $table) {
            $physical = QueryPayload::validatedIdentifier($physical);
        }
        if (!str_contains($physical, '.')) {
            return $this->wrapIdentifier($physical);
        }

        return implode('.', array_map($this->wrapIdentifier(...), explode('.', $physical)));
    }
}
