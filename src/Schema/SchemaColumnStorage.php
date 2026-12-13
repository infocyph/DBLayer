<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Dialect\SchemaDialect;

/**
 * Native character and binary storage clauses, used only while compiling DDL.
 * @internal
 */
final readonly class SchemaColumnStorage
{
    public function __construct(private SchemaDialect $dialect) {}

    /** @throws SchemaException */
    public function binaryConstraint(ColumnDefinition $column): string
    {
        if ($column->type !== 'binary' || $column->length === null) {
            return '';
        }
        $name = $this->dialect->wrap($column->name);

        return match (true) {
            $this->dialect->isPostgreSql() => sprintf(' CHECK (octet_length(%s) <= %d)', $name, $column->length),
            $this->dialect->isSqlite() => sprintf(" CHECK (%s IS NULL OR (typeof(%s) = 'blob' AND length(%s) <= %d))", $name, $name, $name, $column->length),
            default => '',
        };
    }


    /** @throws SchemaException */
    public function binaryType(ColumnDefinition $column): string
    {
        if ($column->length !== null) {
            if ($column->length < 1 || $column->length > 8000) {
                throw SchemaException::invalid('Bounded binary length must be between 1 and 8000 bytes.');
            }
            if ($this->dialect->isMySqlFamily() || $this->dialect->isSqlServer()) {
                return sprintf('VARBINARY(%d)', $column->length);
            }
        }

        return match (true) {
            $this->dialect->isPostgreSql() => 'BYTEA', $this->dialect->isSqlServer() => 'VARBINARY(MAX)', default => 'BLOB',
        };
    }


    /** @throws SchemaException */
    public function collation(ColumnDefinition $column): string
    {
        if ($column->collation === null) {
            return '';
        }
        if (!in_array($column->type, ['char', 'string', 'text', 'tinyText', 'mediumText', 'longText'], true)) {
            throw SchemaException::invalid('Explicit collation requires a character column.');
        }
        $name = $column->collation;
        if (!$this->dialect->isPostgreSql()) {
            Blueprint::assertUnqualifiedIdentifier($name);
        }
        $wrapped = $this->dialect->wrap($name);
        if ($this->dialect->isMySqlFamily() || $this->dialect->isSqlServer()) {
            return ' COLLATE ' . $name;
        }

        return ' COLLATE ' . $wrapped;
    }


    /** @throws SchemaException */
    public function validateGenerated(ColumnDefinition $column): void
    {
        if ($column->generatedExpression === null) {
            return;
        }
        if ($column->type === 'binary' && $column->length !== null) {
            throw SchemaException::unsupported($this->dialect->name(), 'bounded generated binary column');
        }
        if ($column->collation !== null && $this->dialect->isSqlServer()) {
            throw SchemaException::unsupported($this->dialect->name(), 'collation on a computed column');
        }
    }

    /** @throws SchemaException */
    public function validatePostgresChange(ColumnDefinition $column): void
    {
        if ($column->type === 'binary' && $column->length !== null) {
            throw SchemaException::unsupported($this->dialect->name(), 'change bounded binary column without explicit CHECK lifecycle');
        }
    }
}
