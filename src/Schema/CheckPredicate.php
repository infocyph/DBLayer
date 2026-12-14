<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Dialect\SchemaDialect;

/**
 * Structured, migration-only CHECK predicate. SQL fragments are not accepted
 * as column names, operators or scalar values.
 */
final readonly class CheckPredicate
{
    private const array OPERATORS = ['=', '<>', '!=', '<', '<=', '>', '>='];

    /**
     * @param bool|float|int|string|list<bool|float|int|string>|null $value
     * @param list<self> $children
     * @throws SchemaException
     */
    private function __construct(
        private string $column,
        private string $operator,
        private bool|float|int|string|array|null $value,
        private bool $columnValue = false,
        private array $children = [],
        private bool $byteLength = false,
    ) {
        if ($children === []) {
            Blueprint::assertUnqualifiedIdentifier($column);
        }
    }

    /** @throws SchemaException */
    public static function allOf(self $first, self ...$rest): self
    {
        return new self('', 'AND', null, children: [$first, ...array_values($rest)]);
    }

    /** @throws SchemaException */
    public static function anyOf(self $first, self ...$rest): self
    {
        return new self('', 'OR', null, children: [$first, ...array_values($rest)]);
    }

    /** @throws SchemaException */
    public static function byteLengthEquals(string $column, string $lengthColumn): self
    {
        Blueprint::assertUnqualifiedIdentifier($lengthColumn);

        return new self($column, '=', $lengthColumn, true, byteLength: true);
    }

    /** @throws SchemaException */
    public static function compare(string $column, string $operator, bool|float|int|string $value): self
    {
        self::validateComparison($operator);
        self::validateScalar($value);

        return new self($column, $operator, $value);
    }

    /** @throws SchemaException */
    public static function compareColumns(string $column, string $operator, string $other): self
    {
        self::validateComparison($operator);
        Blueprint::assertUnqualifiedIdentifier($other);

        return new self($column, $operator, $other, true);
    }

    /**
     * @param array<array-key, bool|float|int|string> $values
     * @throws SchemaException
     */
    public static function in(string $column, array $values, bool $negated = false): self
    {
        if ($values === [] || !array_is_list($values)) {
            throw SchemaException::invalid('CHECK membership requires a nonempty list of scalar values.');
        }
        foreach ($values as $value) {
            self::validateScalar($value);
        }

        return new self($column, $negated ? 'NOT IN' : 'IN', $values);
    }

    /** @throws SchemaException */
    public static function isNull(string $column, bool $negated = false): self
    {
        return new self($column, $negated ? 'IS NOT NULL' : 'IS NULL', null);
    }

    /** @throws SchemaException */
    public static function negate(self $predicate): self
    {
        return new self('', 'NOT', null, children: [$predicate]);
    }

    /** @return list<string> */
    public function columns(): array
    {
        if ($this->children !== []) {
            return array_merge(...array_map(static fn(self $child): array => $child->columns(), $this->children));
        }

        return $this->columnValue && is_string($this->value) ? [$this->column, $this->value] : [$this->column];
    }

    /** @throws SchemaException */
    public function compile(SchemaDialect $dialect): string
    {
        if ($this->children !== []) {
            return $this->compileGroup($dialect);
        }
        $left = $this->compileLeft($dialect) . ' ' . $this->operator;
        if ($this->value === null) {
            return $left;
        }
        if (is_array($this->value)) {
            $values = array_map(fn(bool|float|int|string $value): string => $this->compileScalar($dialect, $value), $this->value);

            return $left . ' (' . implode(', ', $values) . ')';
        }
        $right = $this->columnValue && is_string($this->value)
            ? $dialect->wrap($this->value)
            : $this->compileScalar($dialect, $this->value);

        return $left . ' ' . $right;
    }

    /** @throws SchemaException */
    private static function validateComparison(string $operator): void
    {
        if (!in_array($operator, self::OPERATORS, true)) {
            throw SchemaException::invalid('Unsupported CHECK comparison operator.');
        }
    }

    /** @throws SchemaException */
    private static function validateScalar(bool|float|int|string $value): void
    {
        if (is_float($value) && !is_finite($value)) {
            throw SchemaException::invalid('CHECK numeric values must be finite.');
        }
        if (is_string($value) && (str_contains($value, '\\') || str_contains($value, "\0"))) {
            throw SchemaException::invalid('CHECK string values cannot contain backslashes or NUL bytes.');
        }
    }

    /** @throws SchemaException */
    private function compileGroup(SchemaDialect $dialect): string
    {
        $children = array_map(static fn(self $child): string => '(' . $child->compile($dialect) . ')', $this->children);
        if ($this->operator === 'NOT') {
            return 'NOT ' . implode('', $children);
        }

        return implode(' ' . $this->operator . ' ', $children);
    }

    /** @throws SchemaException */
    private function compileLeft(SchemaDialect $dialect): string
    {
        $column = $dialect->wrap($this->column);
        if (!$this->byteLength) {
            return $column;
        }

        return match (true) {
            $dialect->isSqlServer() => 'DATALENGTH(' . $column . ')',
            $dialect->isSqlite() => 'length(' . $column . ')',
            default => 'octet_length(' . $column . ')',
        };
    }

    private function compileScalar(SchemaDialect $dialect, bool|float|int|string $value): string
    {
        if (is_bool($value)) {
            return $dialect->isPostgreSql() ? ($value ? 'TRUE' : 'FALSE') : (string) (int) $value;
        }
        if (is_string($value)) {
            return ($dialect->isSqlServer() ? "N'" : "'") . str_replace("'", "''", $value) . "'";
        }

        return is_float($value) ? sprintf('%.17H', $value) : (string) $value;
    }
}
