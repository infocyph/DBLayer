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

    private function __construct(
        private string $column,
        private string $operator,
        private bool|float|int|string|null $value,
        private bool $columnValue = false,
    ) {}

    /** @throws SchemaException */
    public static function compare(string $column, string $operator, bool|float|int|string $value): self
    {
        self::validateComparison($column, $operator);
        if (is_float($value) && !is_finite($value)) {
            throw SchemaException::invalid('CHECK numeric values must be finite.');
        }
        if (is_string($value) && (str_contains($value, "\\") || str_contains($value, "\0"))) {
            throw SchemaException::invalid('CHECK string values cannot contain backslashes or NUL bytes.');
        }

        return new self($column, $operator, $value);
    }

    /** @throws SchemaException */
    public static function compareColumns(string $column, string $operator, string $other): self
    {
        self::validateComparison($column, $operator);
        Blueprint::assertUnqualifiedIdentifier($other);

        return new self($column, $operator, $other, true);
    }

    /** @throws SchemaException */
    public static function isNull(string $column, bool $negated = false): self
    {
        Blueprint::assertUnqualifiedIdentifier($column);

        return new self($column, $negated ? 'IS NOT NULL' : 'IS NULL', null);
    }

    /** @return non-empty-list<string> */
    public function columns(): array
    {
        return $this->columnValue && is_string($this->value) ? [$this->column, $this->value] : [$this->column];
    }

    /** @throws SchemaException */
    public function compile(SchemaDialect $dialect): string
    {
        $left = $dialect->wrap($this->column) . ' ' . $this->operator;
        if ($this->value === null) {
            return $left;
        }
        $right = $this->columnValue && is_string($this->value)
            ? $dialect->wrap($this->value)
            : $this->compileScalar($dialect, $this->value);

        return $left . ' ' . $right;
    }

    /** @throws SchemaException */
    private static function validateComparison(string $column, string $operator): void
    {
        Blueprint::assertUnqualifiedIdentifier($column);
        if (!in_array($operator, self::OPERATORS, true)) {
            throw SchemaException::invalid('Unsupported CHECK comparison operator.');
        }
    }

    private function compileScalar(SchemaDialect $dialect, bool|float|int|string $value): string
    {
        if (is_bool($value)) {
            return $dialect->isPostgreSql() ? ($value ? 'TRUE' : 'FALSE') : (string) (int) $value;
        }
        if (is_string($value)) {
            return ($dialect->isSqlServer() ? "N'" : "'") . str_replace("'", "''", $value) . "'";
        }

        return (string) $value;
    }
}
