<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Repository;

use InvalidArgumentException;

/** Internal typed helpers shared by repository relation infrastructure. */
final class RepositorySupport
{
    private function __construct() {}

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
     * @return array{0:list<string>,1:list<string>}
     */
    public static function projection(array $requested, string $key): array
    {
        if (in_array('*', $requested, true) || in_array($key, $requested, true)) {
            return [$requested, []];
        }

        return [[...$requested, $key], [$key]];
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
