<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Repository;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Query\Expression;
use Infocyph\DBLayer\Query\QueryBuilder;
use InvalidArgumentException;

/** Internal typed helpers shared by repository relation infrastructure. */
final class RepositorySupport
{
    private function __construct() {}

    /**
     * @param list<array<string,int|float|string|bool>> $tuples
     * @param list<string> $keys
     * @return array<string,mixed>
     * @throws \Throwable
     */
    public static function aggregateTuples(Connection $connection, QueryBuilder $builder, array $tuples, array $keys, bool $composite, int $batchSize): array
    {
        $size = $connection->safeBatchSize(count($keys), count($builder->getBindings()), min($batchSize, 250));
        $aggregates = [];
        foreach (array_chunk($tuples, $size) as $batch) {
            $chunk = clone $builder;
            self::whereTuples($chunk, $batch);
            foreach (self::rows($chunk->get()) as $row) {
                $key = self::tuple($row, $keys);
                if ($key !== null) {
                    $identity = $composite ? self::tupleKey($key) : self::key(reset($key));
                    $aggregates[$identity] = $row['aggregate'] ?? null;
                }
            }
        }

        return $aggregates;
    }

    /**
     * @return non-empty-string
     * @throws \InvalidArgumentException
     */
    public static function column(string $column): string
    {
        $column = trim($column);
        if ($column === '') {
            throw new InvalidArgumentException('Repository column names must not be empty.');
        }

        return $column;
    }

    public static function compare(mixed $left, mixed $right): int
    {
        if (is_int($left) && is_int($right)) {
            return $left <=> $right;
        }

        if (is_numeric($left) && is_numeric($right)) {
            return self::compareNumericValues($left, $right);
        }

        if (is_scalar($left) && is_scalar($right)) {
            return (string) $left <=> (string) $right;
        }

        return 0;
    }

    /**
     * @param non-empty-list<string> $keys
     * @param list<mixed> $ids
     * @param list<Expression|string> $columns
     * @return list<array<string,mixed>>
     * @throws \Throwable
     */
    public static function findTuples(Connection $connection, QueryBuilder $base, array $keys, array $ids, array $columns): array
    {
        $tuples = [];
        foreach ($ids as $id) {
            $tuple = self::identity($keys, $id);
            $tuples[self::tupleKey($tuple)] = $tuple;
        }
        $columns = $columns === [] ? ['*'] : $columns;
        $internal = in_array('*', $columns, true) ? [] : array_diff($keys, $columns);
        $base->select([...$columns, ...$internal]);
        $internal = array_fill_keys($internal, true);
        $rows = [];
        $size = $connection->safeBatchSize(count($keys), count($base->getBindings()), 250);
        foreach (array_chunk($tuples, $size) as $batch) {
            $query = clone $base;
            self::whereTuples($query, $batch);
            foreach ($query->get() as $row) {
                $tuple = self::tuple($row, $keys);
                if ($tuple !== null) {
                    $rows[self::tupleKey($tuple)] = array_diff_key($row, $internal);
                }
            }
        }

        return array_values(array_intersect_key(array_replace($tuples, $rows), $rows));
    }

    /**
     * @param non-empty-list<string> $columns
     * @return array<string,mixed>
     * @throws InvalidArgumentException
     */
    public static function identity(array $columns, mixed $id): array
    {
        if (count($columns) === 1) {
            return [$columns[0] => $id];
        }
        if (!is_array($id) || count($id) !== count($columns) || ($identity = self::tuple($id, $columns)) === null) {
            throw new InvalidArgumentException('A composite key requires one non-null scalar for every declared column.');
        }

        return $identity;
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function key(mixed $value): string
    {
        return match (true) {
            is_int($value), is_string($value) => 'scalar:' . $value,
            is_float($value) => 'float:' . serialize($value),
            is_bool($value) => 'bool:' . ($value ? '1' : '0'),
            $value === null => 'null:',
            default => throw new InvalidArgumentException('Relation keys must be scalar or null.'),
        };
    }

    /**
     * Retain a mapping key for relation matching and identify it for later removal.
     *
     * @param list<string> $requested
     * @param string|list<string> $key
     * @return array{0:list<string>,1:list<string>}
     */
    public static function projection(array $requested, string|array $key): array
    {
        $extra = in_array('*', $requested, true)
            ? []
            : array_values(array_diff((array) $key, $requested));

        return [[...$requested, ...$extra], $extra];
    }

    /**
     * @param list<array<string,mixed>> $parents
     * @param list<string> $parentKeys
     * @param list<string> $relatedKeys
     * @return list<array<string,int|float|string|bool>>
     * @throws InvalidArgumentException
     */
    public static function relatedTuples(array $parents, array $parentKeys, array $relatedKeys): array
    {
        $tuples = [];
        foreach ($parents as $parent) {
            $tuple = self::tuple($parent, $parentKeys);
            if ($tuple !== null) {
                $tuples[self::tupleKey($tuple)] = array_combine($relatedKeys, array_values($tuple));
            }
        }

        return array_values($tuples);
    }

    /**
     * @param string|array<int|string,string|callable(\Infocyph\DBLayer\Query\QueryBuilder):void> $relations
     * @return list<array{0:string,1:(callable(\Infocyph\DBLayer\Query\QueryBuilder):void)|null}>
     * @throws \InvalidArgumentException
     */
    public static function relationConstraints(string|array $relations): array
    {
        $entries = is_string($relations) ? [$relations] : $relations;
        $normalized = [];
        foreach ($entries as $name => $constraint) {
            if (is_int($name)) {
                if (!is_string($constraint)) {
                    throw new InvalidArgumentException('Numeric relation entries must contain relation names.');
                }
                $normalized[] = [$constraint, null];

                continue;
            }
            if (!is_callable($constraint)) {
                throw new InvalidArgumentException(sprintf('Relation constraint for [%s] must be callable.', $name));
            }
            $normalized[] = [$name, $constraint];
        }

        return $normalized;
    }

    /** @return array<string,mixed>|null */
    public static function row(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        foreach (array_keys($value) as $key) {
            if (!is_string($key)) {
                return null;
            }
        }

        /** @var array<string,mixed> $value */
        return $value;
    }

    /**
     * @param iterable<mixed> $values
     * @return list<array<string,mixed>>
     */
    public static function rows(iterable $values): array
    {
        $rows = [];
        foreach ($values as $value) {
            $row = self::row($value);
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param non-empty-list<string> $columns
     * @throws InvalidArgumentException
     */
    public static function singleKey(array $columns, ?string $override = null): string
    {
        if ($override !== null) {
            return $override;
        }
        if (count($columns) > 1) {
            throw new InvalidArgumentException('Composite repositories require an explicit single-column key for this operation.');
        }

        return $columns[0];
    }

    /**
     * @param list<string> $columns
     * @param array<array-key,mixed> $row
     * @return array<string,int|float|string|bool>|null
     * @throws InvalidArgumentException
     */
    public static function tuple(array $row, array $columns): ?array
    {
        $tuple = [];
        foreach ($columns as $column) {
            $value = self::value($row[$column] ?? null);
            if ($value === null) {
                return null;
            }
            $tuple[$column] = $value;
        }

        return $tuple;
    }

    /**
     * @param array<string,mixed> $tuple
     * @throws InvalidArgumentException
     */
    public static function tupleKey(array $tuple): string
    {
        return serialize(array_map(self::key(...), array_values($tuple)));
    }

    /**
     * @param list<string> $columns
     * @return list<non-empty-string>
     * @throws \InvalidArgumentException
     */
    public static function uniqueColumns(array $columns): array
    {
        $unique = [];
        foreach ($columns as $column) {
            $column = self::column($column);
            $unique[$column] = true;
        }

        return array_keys($unique);
    }

    /**
     * @param list<mixed> $values
     * @return list<int|float|string|bool>
     * @throws \InvalidArgumentException
     */
    public static function uniqueValues(array $values): array
    {
        $unique = [];
        foreach ($values as $value) {
            $value = self::value($value);
            if ($value !== null) {
                $unique[self::key($value)] = $value;
            }
        }

        return array_values($unique);
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function value(mixed $value): int|float|string|bool|null
    {
        if ($value === null || is_int($value) || is_float($value) || is_string($value) || is_bool($value)) {
            return $value;
        }

        throw new InvalidArgumentException('Relation keys must be scalar or null.');
    }

    /**
     * @param non-empty-list<array<string,mixed>> $tuples
     * @throws \Throwable
     */
    public static function whereTuples(QueryBuilder $query, array $tuples): void
    {
        $query->whereNested(static function (QueryBuilder $group) use ($tuples): void {
            foreach ($tuples as $tuple) {
                $group->whereNested(static function (QueryBuilder $row) use ($tuple): void {
                    foreach ($tuple as $column => $value) {
                        $row->where(self::column($column), '=', $value);
                    }
                }, 'or');
            }
        });
    }

    /**
     * @param int|float|numeric-string $left
     * @param int|float|numeric-string $right
     */
    private static function compareNumericValues(int|float|string $left, int|float|string $right): int
    {
        $leftParts = self::numericParts(self::numericString($left));
        $rightParts = self::numericParts(self::numericString($right));

        if ($leftParts === null || $rightParts === null) {
            return ((float) $left) <=> ((float) $right);
        }

        [$leftSign, $leftDigits, $leftPoint] = $leftParts;
        [$rightSign, $rightDigits, $rightPoint] = $rightParts;

        if ($leftSign !== $rightSign) {
            return $leftSign <=> $rightSign;
        }
        if ($leftSign === 0) {
            return 0;
        }

        $magnitude = $leftPoint <=> $rightPoint;
        if ($magnitude === 0) {
            $length = max(strlen($leftDigits), strlen($rightDigits));
            $magnitude = strcmp(
                str_pad($leftDigits, $length, '0'),
                str_pad($rightDigits, $length, '0'),
            ) <=> 0;
        }

        return $leftSign < 0 ? -$magnitude : $magnitude;
    }

    /** @return array{0:-1|0|1,1:string,2:int}|null */
    private static function numericParts(string $value): ?array
    {
        if (preg_match(
            '/^([+-]?)(?=\d|\.\d)(\d*)(?:\.(\d*))?(?:[eE]([+-]?\d+))?$/D',
            trim($value),
            $matches,
        ) !== 1) {
            return null;
        }

        $integer = $matches[2];
        $fraction = $matches[3] ?? '';
        $exponent = isset($matches[4]) ? (int) $matches[4] : 0;
        $combined = $integer . $fraction;
        $leadingZeros = strspn($combined, '0');
        $digits = substr($combined, $leadingZeros);

        if ($digits === '') {
            return [0, '0', 0];
        }

        $sign = $matches[1] === '-' ? -1 : 1;
        $point = strlen($integer) - $leadingZeros + $exponent;

        return [$sign, $digits, $point];
    }

    /** @param int|float|numeric-string $value */
    private static function numericString(int|float|string $value): string
    {
        return is_float($value) ? sprintf('%.17H', $value) : (string) $value;
    }
}
