<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Driver\Concerns;

use Infocyph\DBLayer\Query\Core\QueryPayload;
use Infocyph\DBLayer\Query\JoinClause;
use LogicException;
use Stringable;

trait CompilesJoins
{
    /** @throws \LogicException */
    protected function compileJoins(QueryPayload $payload): string
    {
        $joins = [];
        foreach ($payload->joins as $join) {
            $joins[] = $this->compileJoinRepresentation($join);
        }

        return implode(' ', $joins);
    }

    /**
     * @param array<array-key,mixed> $condition
     * @throws \LogicException
     */
    private function compileJoinCondition(array $condition): string
    {
        $type = $this->arrayString($condition, 'type');

        return match ($type) {
            'basic' => sprintf(
                '%s %s %s',
                $this->wrapPredicateIdentifier($this->arrayString($condition, 'first')),
                $this->compileComparisonOperator($this->stringValue($condition['operator'] ?? '=', '=')),
                $this->wrapPredicateIdentifier($this->arrayString($condition, 'second')),
            ),
            'where' => sprintf(
                '%s %s ?',
                $this->wrapPredicateIdentifier($this->arrayString($condition, 'column')),
                $this->compileComparisonOperator($this->stringValue($condition['operator'] ?? '=', '=')),
            ),
            'whereIn' => ($condition['values'] ?? []) === []
                ? '0 = 1'
                : sprintf(
                    '%s IN (%s)',
                    $this->wrapPredicateIdentifier($this->arrayString($condition, 'column')),
                    implode(', ', array_fill(0, count((array) $condition['values']), '?')),
                ),
            'whereNull' => $this->wrapPredicateIdentifier($this->arrayString($condition, 'column')) . ' IS NULL',
            'whereNotNull' => $this->wrapPredicateIdentifier($this->arrayString($condition, 'column')) . ' IS NOT NULL',
            default => throw new LogicException("Unsupported JOIN condition type: {$type}"),
        };
    }

    /**
     * @param array<array-key,mixed> $conditions
     * @throws \LogicException
     */
    private function compileJoinConditionList(array $conditions): string
    {
        $segments = [];
        foreach ($conditions as $condition) {
            if (!is_array($condition)) {
                throw new LogicException('JOIN conditions require a structured payload.');
            }
            $boolean = $segments === [] ? '' : strtoupper($this->arrayString($condition, 'boolean', 'and')) . ' ';
            $segments[] = $boolean . $this->compileJoinCondition($condition);
        }

        return $segments === [] ? '' : ' ON ' . implode(' ', $segments);
    }

    /**
     * @param array<string,mixed>|object $join
     * @throws \LogicException
     */
    private function compileJoinRepresentation(array|object $join): string
    {
        return match (true) {
            $join instanceof JoinClause => $this->compileStructuredJoin($join->toArray()),
            is_array($join) => $this->compileStructuredJoin($join),
            $join instanceof Stringable => $join->__toString(),
            default => throw new LogicException('Unsupported JOIN representation in payload.'),
        };
    }

    /**
     * @param array<string,mixed> $join
     * @throws \LogicException
     */
    private function compileStructuredJoin(array $join): string
    {
        $table = $this->arrayString($join, 'table');
        $query = $join['query'] ?? null;
        if ($table === '' && !$query instanceof QueryPayload) {
            throw new LogicException('JOIN payload requires a table or structured child query.');
        }

        $type = match (strtolower($this->arrayString($join, 'type', 'inner'))) {
            'left' => 'LEFT',
            'right' => 'RIGHT',
            'cross' => 'CROSS',
            default => 'INNER',
        };
        $tableSql = $query instanceof QueryPayload
            ? '(' . $this->compileChildPayload($query) . ')'
            : (($join['subquery'] ?? false) === true ? $table : $this->wrapTableIdentifier($table));
        $alias = $this->arrayString($join, 'alias');
        $tableSql .= $alias === '' ? '' : ' AS ' . $this->wrapIdentifier($alias);

        return sprintf('%s JOIN %s%s', $type, $tableSql, $this->compileStructuredJoinCondition($join));
    }

    /**
     * @param array<string,mixed> $join
     * @throws \LogicException
     */
    private function compileStructuredJoinCondition(array $join): string
    {
        if (is_array($join['conditions'] ?? null)) {
            return $this->compileJoinConditionList($join['conditions']);
        }

        if (!isset($join['first'], $join['operator'], $join['second'])) {
            return '';
        }

        return sprintf(
            ' ON %s %s %s',
            $this->wrapPredicateIdentifier($this->stringValue($join['first'])),
            $this->compileComparisonOperator($this->stringValue($join['operator'])),
            $this->wrapPredicateIdentifier($this->stringValue($join['second'])),
        );
    }
}
