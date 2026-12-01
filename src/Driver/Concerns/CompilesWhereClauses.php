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

        return sprintf(
            '%s %s ?',
            $this->wrapColumnIdentifier($column),
            $this->compileComparisonOperator($this->stringValue($where['operator'] ?? '=', '=')),
        );
    }

    /** @param array<string,mixed> $where */
    protected function compileWhereBetween(array $where): string
    {
        $column = $this->stringValue($where['column'] ?? null);
        $values = $where['values'] ?? null;
        $arity = is_array($values) ? count($values) : $values;
        if ($column === '' || !is_int($arity) || $arity < 2) {
            return '';
        }

        return sprintf(
            '%s %sBETWEEN ? AND ?',
            $this->wrapColumnIdentifier($column),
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
            $this->wrapColumnIdentifier($first),
            $this->compileComparisonOperator($this->stringValue($where['operator'] ?? '=', '=')),
            $this->wrapColumnIdentifier($second),
        );
    }

    /** @param array<string,mixed> $where */
    protected function compileWhereIn(array $where): string
    {
        $column = $this->stringValue($where['column'] ?? null);
        $values = $where['values'] ?? null;
        $arity = is_array($values) ? count($values) : $values;
        if ($column === '' || !is_int($arity) || $arity < 0) {
            return '';
        }

        $not = ($where['not'] ?? false) === true;
        if ($arity === 0) {
            return $not ? '1 = 1' : '0 = 1';
        }

        return sprintf(
            '%s %sIN (%s)',
            $this->wrapColumnIdentifier($column),
            $not ? 'NOT ' : '',
            implode(', ', array_fill(0, $arity, '?')),
        );
    }

    /** @param array<string,mixed> $where */
    protected function compileWhereNull(array $where): string
    {
        $column = $this->stringValue($where['column'] ?? null);
        if ($column === '') {
            return '';
        }

        return sprintf(
            '%s IS %sNULL',
            $this->wrapColumnIdentifier($column),
            ($where['not'] ?? false) === true ? 'NOT ' : '',
        );
    }

    /** @param array<string,mixed> $where */
    protected function compileWhereRaw(array $where): string
    {
        return $this->stringValue($where['sql'] ?? null);
    }

    /**
     * @throws \LogicException
     */
    protected function compileWheres(QueryPayload $payload): string
    {
        $segments = [];

        foreach ($payload->whereSyntax as $where) {
            $type = $this->stringValue($where['type'] ?? 'basic', 'basic');
            $segment = $this->compileWhereComponent($type, $where);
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
            'raw' => $this->compileWhereRaw($where),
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

        return '(' . $this->compileWheres($query) . ')';
    }
}
