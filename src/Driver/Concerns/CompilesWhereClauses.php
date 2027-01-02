<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Driver\Concerns;

use Infocyph\DBLayer\Query\Core\QueryPayload;
use LogicException;

trait CompilesWhereClauses
{
    /**
     * @param array<string,mixed> $where
     * @throws \LogicException
     */
    protected function compileWhereBasic(array $where): string
    {
        $column = $this->stringValue($where['column'] ?? null);
        if ($column === '') {
            return '';
        }

        $query = $where['query'] ?? null;

        return sprintf(
            '%s %s %s',
            $this->wrapPredicateIdentifier($column),
            $this->compileComparisonOperator($this->stringValue($where['operator'] ?? '=', '=')),
            $query instanceof QueryPayload ? '(' . $this->compileChildPayload($query) . ')' : '?',
        );
    }

    /**
     * @param array<string,mixed> $where
     * @throws \LogicException
     */
    protected function compileWhereBetween(array $where): string
    {
        $column = $this->stringValue($where['column'] ?? null);
        $values = $where['values'] ?? null;
        if ($column === '' || !is_array($values) || count($values) < 2) {
            return '';
        }

        return sprintf(
            '%s %sBETWEEN ? AND ?',
            $this->wrapPredicateIdentifier($column),
            ($where['not'] ?? false) === true ? 'NOT ' : '',
        );
    }

    /**
     * @param array<string,mixed> $where
     * @throws \LogicException
     */
    protected function compileWhereColumn(array $where): string
    {
        $first = $this->stringValue($where['first'] ?? null);
        $second = $this->stringValue($where['second'] ?? null);
        if ($first === '' || $second === '') {
            return '';
        }

        return sprintf(
            '%s %s %s',
            $this->wrapPredicateIdentifier($first),
            $this->compileComparisonOperator($this->stringValue($where['operator'] ?? '=', '=')),
            $this->wrapPredicateIdentifier($second),
        );
    }

    /**
     * @param array<string,mixed> $where
     * @throws \LogicException
     */
    protected function compileWhereIn(array $where): string
    {
        $column = $this->stringValue($where['column'] ?? null);
        $query = $where['query'] ?? null;
        $not = ($where['not'] ?? false) === true;
        if ($column !== '' && $query instanceof QueryPayload) {
            return $this->wrapPredicateIdentifier($column) . ($not ? ' NOT IN (' : ' IN (') . $this->compileChildPayload($query) . ')';
        }

        $values = $where['values'] ?? null;
        if ($column === '' || !is_array($values)) {
            return '';
        }

        if ($values === []) {
            return $not ? '1 = 1' : '0 = 1';
        }

        return sprintf(
            '%s %sIN (%s)',
            $this->wrapPredicateIdentifier($column),
            $not ? 'NOT ' : '',
            implode(', ', array_fill(0, count($values), '?')),
        );
    }

    /**
     * @param array<string,mixed> $where
     * @throws \LogicException
     */
    protected function compileWhereNull(array $where): string
    {
        $column = $this->stringValue($where['column'] ?? null);
        if ($column === '') {
            return '';
        }

        return sprintf(
            '%s IS %sNULL',
            $this->wrapPredicateIdentifier($column),
            ($where['not'] ?? false) === true ? 'NOT ' : '',
        );
    }

    /**
     * @param array<string,mixed> $where
     * @throws LogicException
     */
    protected function compileWhereRaw(array $where): string
    {
        $sql = $where['sql'] ?? null;
        if (!is_string($sql) || trim($sql) === '') {
            throw new LogicException('Raw WHERE requires a non-empty SQL string.');
        }

        return $sql;
    }

    /**
     * @throws \LogicException
     */
    protected function compileWheres(QueryPayload $payload): string
    {
        $segments = [];

        foreach ($payload->wheres as $index => $where) {
            $type = $this->stringValue($where['type'] ?? 'basic', 'basic');
            $segment = $type === 'raw'
                ? $this->compileWhereRaw($payload->rawWhereAt($index))
                : $this->compileWhereComponent($type, $where);
            if ($segment === '') {
                throw new LogicException("WHERE component [{$type}] compiled to an empty expression.");
            }

            $boolean = strtolower($this->stringValue($where['boolean'] ?? 'and', 'and')) === 'or' ? 'OR ' : 'AND ';
            $segments[] = $segments === [] ? $segment : $boolean . $segment;
        }

        return implode(' ', $segments);
    }

    /**
     * @param array<string,mixed> $where
     * @throws \LogicException
     */
    private function compileWhereComponent(string $type, array $where): string
    {
        return match ($type) {
            'basic' => $this->compileWhereBasic($where),
            'column' => $this->compileWhereColumn($where),
            'in' => $this->compileWhereIn($where),
            'between' => $this->compileWhereBetween($where),
            'null' => $this->compileWhereNull($where),
            'exists' => $this->compileWhereExists($where),
            'nested' => $this->compileWhereNested($where),
            default => throw new LogicException("Unsupported WHERE type: {$type}"),
        };
    }

    /**
     * @param array<string,mixed> $where
     * @throws \LogicException
     */
    private function compileWhereExists(array $where): string
    {
        $query = $where['query'] ?? null;
        if (!$query instanceof QueryPayload) {
            throw new LogicException('EXISTS requires a structured child query.');
        }

        return (($where['not'] ?? false) === true ? 'NOT ' : '')
            . 'EXISTS (' . $this->compileChildPayload($query) . ')';
    }

    /**
     * @param array<string,mixed> $where
     * @throws \LogicException
     */
    private function compileWhereNested(array $where): string
    {
        $query = $where['query'] ?? null;
        if (!$query instanceof QueryPayload) {
            throw new LogicException('Nested WHERE requires a structured child query.');
        }
        if ($query->lock !== null) {
            throw new LogicException('Nested WHERE predicates do not support row-level locks.');
        }

        return '(' . $this->compileWheres($query) . ')';
    }
}
