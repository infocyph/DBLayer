<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Query\Expression;
use Infocyph\DBLayer\Schema\Concerns\CompilesColumnDefinitions;
use Infocyph\DBLayer\Schema\Dialect\SchemaDialect;
use Infocyph\DBLayer\Schema\Dialect\SchemaDialectRegistry;

final readonly class SchemaColumnCompiler
{
    use CompilesColumnDefinitions;

    private SchemaDialect $dialect;

    public function __construct(string|SchemaDialect $dialect)
    {
        $this->dialect = is_string($dialect) ? SchemaDialectRegistry::resolve($dialect) : $dialect;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function compileType(ColumnDefinition $column): string
    {
        if ($column->autoIncrement && $this->dialect->isPostgreSql()) {
            return $this->serialType($column);
        }

        return match ($column->type) {
            'bigInteger', 'integer', 'mediumInteger', 'smallInteger', 'tinyInteger' => $this->integerType($column),
            'binary' => $this->binaryType($column),
            'boolean' => match (true) {
                $this->dialect->isMySqlFamily() => 'TINYINT(1)', $this->dialect->isSqlServer() => 'BIT', default => 'BOOLEAN',
            },
            'char', 'longText', 'mediumText', 'string', 'text', 'tinyText' => $this->stringType($column),
            'date' => 'DATE',
            'dateTime', 'dateTimeTz', 'time', 'timeTz', 'timestamp', 'timestampTz' => $this->temporalColumnType($column),
            'decimal', 'double', 'float' => $this->numericType($column),
            'enum' => $this->choiceType($column, false), 'geography' => $this->spatialType($column, true), 'geometry' => $this->spatialType($column, false),
            'ipAddress', 'macAddress' => $this->networkType($column), 'json', 'jsonb' => $this->jsonType($column), 'set' => $this->choiceType($column, true),
            'ulid' => $this->dialect->isSqlite() ? 'TEXT' : 'CHAR(26)', 'uuid' => $this->uuidType(), 'vector' => $this->vectorType($column), 'year' => $this->yearType(),
            default => throw SchemaException::invalid(sprintf('Unknown column type "%s".', $column->type)),
        };
    }

    /** @throws SchemaException */
    private function binaryConstraint(ColumnDefinition $column): string
    {
        if ($column->type !== 'binary' || $column->length === null) {
            return '';
        }
        $name = $this->wrap($column->name);

        return match (true) {
            $this->dialect->isPostgreSql() => sprintf(' CHECK (octet_length(%s) <= %d)', $name, $column->length),
            $this->dialect->isSqlite() => sprintf(" CHECK (%s IS NULL OR (typeof(%s) = 'blob' AND length(%s) <= %d))", $name, $name, $name, $column->length),
            default => '',
        };
    }

    /** @throws SchemaException */
    private function binaryType(ColumnDefinition $column): string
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

    private function booleanDefault(bool $value): string
    {
        $literals = $this->dialect->isPostgreSql() ? ['FALSE', 'TRUE'] : ['0', '1'];

        return $literals[(int) $value];
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function choiceConstraint(ColumnDefinition $column): string
    {
        if ($column->type !== 'enum' || $this->dialect->isMySqlFamily()) {
            return '';
        }

        return sprintf(' CHECK (%s IN (%s))', $this->wrap($column->name), $this->quoteChoices($column));
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function choiceType(ColumnDefinition $column, bool $set): string
    {
        if ($column->allowedValues === []) {
            throw SchemaException::invalid('Choice columns require at least one allowed value.');
        }
        if ($set && !$this->dialect->isMySqlFamily()) {
            throw SchemaException::unsupported($this->dialect->name(), 'set column');
        }
        if ($this->dialect->isMySqlFamily()) {
            return sprintf('%s(%s)', $set ? 'SET' : 'ENUM', $this->quoteChoices($column));
        }

        return match (true) {
            $this->dialect->isSqlite() => 'TEXT', $this->dialect->isSqlServer() => 'NVARCHAR(255)', default => 'VARCHAR(255)',
        };
    }

    /** @throws SchemaException */
    private function collation(ColumnDefinition $column): string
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

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function currentOnUpdate(ColumnDefinition $column): string
    {
        if (!$column->useCurrentOnUpdate) {
            return '';
        }
        if (!$this->dialect->isMySqlFamily()) {
            throw SchemaException::unsupported($this->dialect->name(), 'CURRENT_TIMESTAMP on update');
        }

        return ' ON UPDATE CURRENT_TIMESTAMP';
    }

    private function defaultValue(ColumnDefinition $column): string
    {
        $default = $this->resolvedDefault($column);

        return $default === null ? '' : ' DEFAULT ' . $default;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function generated(ColumnDefinition $column): string
    {
        if ($column->generatedExpression === null || $column->generatedStorage === null) {
            return '';
        }
        if ($this->dialect->isPostgreSql() && $column->generatedStorage === 'virtual') {
            throw SchemaException::unsupported($this->dialect->name(), 'virtual generated column');
        }
        if ($this->dialect->isSqlServer()) {
            return sprintf(' AS (%s)%s', $column->generatedExpression->getValue(), $column->generatedStorage === 'stored' ? ' PERSISTED' : '');
        }

        return sprintf(' GENERATED ALWAYS AS (%s) %s', $column->generatedExpression->getValue(), strtoupper($column->generatedStorage));
    }

    private function integerType(ColumnDefinition $column): string
    {
        if ($this->dialect->isSqlite()) {
            return 'INTEGER';
        }
        $types = ['bigInteger' => 'BIGINT', 'smallInteger' => 'SMALLINT'];
        if ($this->dialect->isMySqlFamily()) {
            $types += ['mediumInteger' => 'MEDIUMINT', 'tinyInteger' => 'TINYINT'];
        }
        if ($this->dialect->isSqlServer()) {
            $types += ['tinyInteger' => 'TINYINT'];
        }

        return $types[$column->type] ?? ['tinyInteger' => 'SMALLINT'][$column->type] ?? 'INTEGER';
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function isSqliteAutoIncrement(ColumnDefinition $column): bool
    {
        if (!$column->autoIncrement || !$this->dialect->isSqlite()) {
            return false;
        }
        if (!$column->primary) {
            throw SchemaException::invalid('SQLite AUTOINCREMENT requires an integer primary key.');
        }

        return true;
    }

    private function jsonType(ColumnDefinition $column): string
    {
        return match (true) {
            $this->dialect->isSqlite() => 'TEXT',
            $this->dialect->isSqlServer() => 'NVARCHAR(MAX)',
            $this->dialect->isPostgreSql() => ['json' => 'JSON', 'jsonb' => 'JSONB'][$column->type],
            default => 'JSON',
        };
    }

    private function networkType(ColumnDefinition $column): string
    {
        $types = match (true) {
            $this->dialect->isPostgreSql() => ['INET', 'MACADDR'],
            $this->dialect->isSqlite() => ['TEXT', 'TEXT'],
            $this->dialect->isSqlServer() => ['NVARCHAR(45)', 'NVARCHAR(17)'],
            default => ['VARCHAR(45)', 'VARCHAR(17)'],
        };

        return $types[(int) ($column->type !== 'ipAddress')];
    }

    private function numericType(ColumnDefinition $column): string
    {
        if ($column->type === 'decimal') {
            return sprintf('DECIMAL(%d, %d)', $column->precision ?? throw SchemaException::invalid('Decimal precision is required.'), $column->scale ?? throw SchemaException::invalid('Decimal scale is required.'));
        }
        if ($this->dialect->isSqlite()) {
            return 'REAL';
        }
        if ($this->dialect->isSqlServer()) {
            return 'FLOAT';
        }

        return $column->type === 'double' && $this->dialect->isPostgreSql() ? 'DOUBLE PRECISION' : strtoupper($column->type);
    }

    private function quoteChoices(ColumnDefinition $column): string
    {
        return implode(', ', array_map(static fn(string $value): string => "'" . str_replace("'", "''", $value) . "'", $column->allowedValues));
    }

    private function quoteDefault(mixed $value): string
    {
        return match (true) {
            $value === null => 'NULL', is_bool($value) => $this->booleanDefault($value), is_int($value) => (string) $value, is_float($value) && is_finite($value) => (string) $value, is_string($value) => "'" . str_replace("'", "''", $value) . "'", $value instanceof Expression => $value->getValue(), default => throw SchemaException::invalid('Schema defaults must be null, boolean, finite numeric, string, or Expression values.'),
        };
    }

    private function resolvedDefault(ColumnDefinition $column): ?string
    {
        if ($column->useCurrent) {
            return 'CURRENT_TIMESTAMP';
        }

        return $column->hasDefault ? $this->quoteDefault($column->default) : null;
    }

    private function serialType(ColumnDefinition $column): string
    {
        return match ($column->type) {
            'bigInteger' => 'BIGSERIAL', 'smallInteger', 'tinyInteger' => 'SMALLSERIAL', default => 'SERIAL',
        };
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function spatialType(ColumnDefinition $column, bool $geography): string
    {
        if ($this->dialect->isSqlite() || ($geography && $this->dialect->isMySqlFamily())) {
            throw SchemaException::unsupported($this->dialect->name(), $column->type . ' column');
        }
        $type = strtoupper($column->spatialSubtype ?? 'geometry');
        $srid = $column->srid ?? 0;
        if ($this->dialect->isMySqlFamily()) {
            return $type . ($srid > 0 ? ' SRID ' . $srid : '');
        }
        if ($this->dialect->isSqlServer()) {
            return $geography ? 'GEOGRAPHY' : 'GEOMETRY';
        }

        return sprintf('%s(%s, %d)', $geography ? 'GEOGRAPHY' : 'GEOMETRY', $type, $srid);
    }

    private function stringType(ColumnDefinition $column): string
    {
        if ($this->dialect->isSqlite()) {
            return 'TEXT';
        }
        $types = match (true) {
            $this->dialect->isSqlServer() => ['char' => 'NCHAR', 'string' => 'NVARCHAR'],
            default => ['char' => 'CHAR', 'string' => 'VARCHAR'],
        };
        if (isset($types[$column->type])) {
            return sprintf('%s(%d)', $types[$column->type], $column->length ?? throw SchemaException::invalid(['char' => 'Character length is required.', 'string' => 'String length is required.'][$column->type]));
        }
        if ($this->dialect->isSqlServer()) {
            return 'NVARCHAR(MAX)';
        }
        $textTypes = ['longText' => 'LONGTEXT', 'mediumText' => 'MEDIUMTEXT', 'tinyText' => 'TINYTEXT'];

        return $this->dialect->isMySqlFamily() ? ($textTypes[$column->type] ?? 'TEXT') : 'TEXT';
    }

    private function temporalColumnType(ColumnDefinition $column): string
    {
        [$mysql, $pgsql] = match ($column->type) {
            'dateTime' => ['DATETIME', 'TIMESTAMP WITHOUT TIME ZONE'], 'dateTimeTz' => ['DATETIME', 'TIMESTAMP WITH TIME ZONE'], 'time' => ['TIME', 'TIME WITHOUT TIME ZONE'], 'timeTz' => ['TIME', 'TIME WITH TIME ZONE'], 'timestampTz' => ['TIMESTAMP', 'TIMESTAMP WITH TIME ZONE'], default => ['TIMESTAMP', 'TIMESTAMP WITHOUT TIME ZONE'],
        };

        return $this->temporalType($mysql, $pgsql, $column);
    }

    private function temporalType(string $mysql, string $pgsql, ColumnDefinition $column): string
    {
        if ($this->dialect->isSqlite()) {
            return 'TEXT';
        }
        $precision = ($column->precision ?? 0) > 0 ? '(' . $column->precision . ')' : '';
        if ($this->dialect->isSqlServer()) {
            return match ($column->type) {
                'dateTime', 'timestamp' => 'DATETIME2' . $precision, 'dateTimeTz', 'timestampTz' => 'DATETIMEOFFSET' . $precision, 'time' => 'TIME' . $precision, 'timeTz' => throw SchemaException::unsupported($this->dialect->name(), 'time with timezone column'), default => 'DATETIME2' . $precision,
            };
        }
        if ($this->dialect->isMySqlFamily()) {
            return $mysql . $precision;
        }
        $separator = strpos($pgsql, ' ');
        if ($separator === false) {
            return $pgsql . $precision;
        }

        return substr($pgsql, 0, $separator) . $precision . substr($pgsql, $separator);
    }

    private function unsigned(ColumnDefinition $column): string
    {
        return $column->unsigned && $this->dialect->isMySqlFamily() ? ' UNSIGNED' : '';
    }

    private function uuidType(): string
    {
        return match (true) {
            $this->dialect->isPostgreSql() => 'UUID', $this->dialect->isMySqlFamily() => 'CHAR(36)', $this->dialect->isSqlServer() => 'UNIQUEIDENTIFIER', default => 'TEXT',
        };
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function validateAutoIncrement(ColumnDefinition $column): void
    {
        if ($column->autoIncrement && !in_array($column->type, ['tinyInteger', 'smallInteger', 'mediumInteger', 'integer', 'bigInteger'], true)) {
            throw SchemaException::invalid('Auto increment is supported only for integer columns.');
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function validateTemporalModifiers(ColumnDefinition $column): void
    {
        if (($column->useCurrent || $column->useCurrentOnUpdate) && !in_array($column->type, ['dateTime', 'dateTimeTz', 'timestamp', 'timestampTz'], true)) {
            throw SchemaException::invalid('Current timestamp modifiers require a date-time or timestamp column.');
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function vectorType(ColumnDefinition $column): string
    {
        if (!$this->dialect->isPostgreSql()) {
            throw SchemaException::unsupported($this->dialect->name(), 'vector column');
        }

        return sprintf('VECTOR(%d)', $column->dimensions ?? throw SchemaException::invalid('Vector dimensions are required.'));
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function wrap(string $identifier): string
    {
        Blueprint::assertUnqualifiedIdentifier($identifier);

        return $this->dialect->wrap($identifier);
    }

    private function yearType(): string
    {
        return match (true) {
            $this->dialect->isMySqlFamily() => 'YEAR', $this->dialect->isPostgreSql(), $this->dialect->isSqlServer() => 'SMALLINT', default => 'INTEGER',
        };
    }
}
