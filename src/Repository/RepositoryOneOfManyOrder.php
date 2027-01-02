<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Repository;

/** Resolve and compare deterministic one-of-many ordering criteria. */
final class RepositoryOneOfManyOrder
{
    private function __construct() {}

    /**
     * @param array<string,'asc'|'desc'> $orders
     * @return list<string>
     */
    public static function columns(array $orders): array
    {
        return array_keys($orders);
    }

    /**
     * @param array<string,mixed> $left
     * @param array<string,mixed> $right
     * @param array<string,'asc'|'desc'> $orders
     */
    public static function compare(array $left, array $right, array $orders): int
    {
        foreach ($orders as $column => $direction) {
            $comparison = self::compareValues($left[$column] ?? null, $right[$column] ?? null);
            if ($comparison !== 0) {
                return $direction === 'desc' ? -$comparison : $comparison;
            }
        }

        return 0;
    }

    /**
     * @return array<string,'asc'|'desc'>
     * @throws \InvalidArgumentException
     */
    public static function resolve(
        RelationDefinition $definition,
        RepositoryDefinition $related,
    ): array {
        $primaryKey = RepositorySupport::singleKey($related->keyColumns);
        $orders = [];

        if ($definition->oneOfManyOrders !== []) {
            foreach ($definition->oneOfManyOrders as $column => $aggregate) {
                $orders[$column] = $aggregate === 'min' ? 'asc' : 'desc';
            }
        } else {
            $column = $definition->oneOfManyColumn ?? $primaryKey;
            $orders[$column] = $definition->oneOfManyAggregate === 'min' ? 'asc' : 'desc';
        }

        if (!array_key_exists($primaryKey, $orders)) {
            $lastDirection = end($orders);
            $orders[$primaryKey] = $lastDirection === 'asc' ? 'asc' : 'desc';
        }

        return $orders;
    }

    private static function compareValues(mixed $left, mixed $right): int
    {
        if ($left === $right) {
            return 0;
        }
        if ($left === null) {
            return -1;
        }
        if ($right === null) {
            return 1;
        }

        if (is_numeric($left) && is_numeric($right)) {
            return RepositorySupport::compare($left, $right);
        }

        if (is_bool($left) && is_bool($right)) {
            return $left <=> $right;
        }

        if (is_scalar($left) && is_scalar($right)) {
            return strcmp((string) $left, (string) $right) <=> 0;
        }

        return strcmp(serialize($left), serialize($right)) <=> 0;
    }
}
