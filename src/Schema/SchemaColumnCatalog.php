<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Dialect\SchemaDialectRegistry;
use Infocyph\DBLayer\Schema\Dialect\SQLiteSchemaDialect;

/**
 * Authoritative ordinary-table column catalog reads.
 *
 * @internal
 * @phpstan-type ColumnRow array{namespace:string,table:string,name:string,ordinal:int,nativeType:string,declaredNotNull:bool,nativeDefault:?string,collation:?string,nativeIdentity:?bool,sqliteAutoincrement:?bool,generated:?bool,generatedExpression:?string,characterMaximumLength:?int,characterOctetLength:?int,numericPrecision:?int,numericScale:?int}
 * @psalm-type ColumnRow = array{namespace:string,table:string,name:string,ordinal:int,nativeType:string,declaredNotNull:bool,nativeDefault:?string,collation:?string,nativeIdentity:?bool,sqliteAutoincrement:?bool,generated:?bool,generatedExpression:?string,characterMaximumLength:?int,characterOctetLength:?int,numericPrecision:?int,numericScale:?int}
 */
final class SchemaColumnCatalog
{
    /**
     * @return non-empty-list<ColumnRow>
     * @throws \Throwable
     */
    public static function read(Connection $connection, ?string $namespace, string $table): array
    {
        Blueprint::assertUnqualifiedIdentifier($table);
        if ($namespace !== null) {
            Blueprint::assertUnqualifiedIdentifier($namespace);
        }
        $driver = $connection->getDriverName();
        $dialect = SchemaDialectRegistry::resolve($driver);
        $identity = $dialect->wrap($namespace === null ? $table : $namespace . '.' . $table);
        [$sql, $bindings] = self::query($driver, $namespace, $table, $identity);
        $rows = $connection->selectSchemaRows($sql, $bindings);
        if ($rows === []) {
            throw SchemaException::invalid('Ordinary table column metadata is absent or not visible.');
        }

        $columns = array_map(self::normalize(...), $rows);
        if ($driver === 'sqlite') {
            return self::sqliteDeclarations($connection, $columns);
        }

        return $columns;
    }

    /**
     * @param array<string,mixed> $row
     * @return ColumnRow
     * @throws SchemaException
     */
    private static function normalize(array $row): array
    {
        $namespace = $row['namespace_name'] ?? null;
        $table = $row['table_name'] ?? null;
        $name = $row['column_name'] ?? null;
        $type = $row['native_type'] ?? null;
        $ordinal = filter_var($row['ordinal_position'] ?? null, FILTER_VALIDATE_INT);
        $notNull = $row['not_null'] ?? null;
        $default = $row['native_default'] ?? null;
        if (!is_string($namespace) || !is_string($table) || !is_string($name) || !is_string($type)
            || $ordinal === false || $ordinal < 1 || !in_array($notNull, [0, 1, '0', '1'], true)
            || !array_key_exists('native_default', $row) || ($default !== null && !is_scalar($default))) {
            throw SchemaException::invalid('Database returned incomplete or invalid column metadata.');
        }

        return [
            'namespace' => $namespace,
            'table' => $table,
            'name' => $name,
            'ordinal' => $ordinal,
            'nativeType' => $type,
            'declaredNotNull' => $notNull === 1 || $notNull === '1',
            'nativeDefault' => $default === null ? null : (string) $default,
            'collation' => self::nullableString($row, 'collation_name'),
            'nativeIdentity' => self::nullableFlag($row, 'native_identity'),
            'sqliteAutoincrement' => null,
            'generated' => self::nullableFlag($row, 'generated_flag'),
            'generatedExpression' => self::nullableString($row, 'generated_expression'),
            'characterMaximumLength' => self::nullableInteger($row, 'character_maximum_length'),
            'characterOctetLength' => self::nullableInteger($row, 'character_octet_length'),
            'numericPrecision' => self::nullableInteger($row, 'numeric_precision'),
            'numericScale' => self::nullableInteger($row, 'numeric_scale'),
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @throws SchemaException
     */
    private static function nullableFlag(array $row, string $key): ?bool
    {
        if (!array_key_exists($key, $row) || !in_array($row[$key], [null, 0, 1, '0', '1'], true)) {
            throw SchemaException::invalid(sprintf('Invalid catalog flag "%s".', $key));
        }

        return match ($row[$key]) {
            null => null,
            1, '1' => true,
            default => false,
        };
    }

    /**
     * @param array<string,mixed> $row
     * @throws SchemaException
     */
    private static function nullableInteger(array $row, string $key): ?int
    {
        if (!array_key_exists($key, $row)) {
            throw SchemaException::invalid(sprintf('Missing catalog integer "%s".', $key));
        }
        if ($row[$key] === null) {
            return null;
        }
        $value = filter_var($row[$key], FILTER_VALIDATE_INT);
        if ($value === false) {
            throw SchemaException::invalid(sprintf('Invalid catalog integer "%s".', $key));
        }

        return $value;
    }

    /**
     * @param array<string,mixed> $row
     * @throws SchemaException
     */
    private static function nullableString(array $row, string $key): ?string
    {
        if (!array_key_exists($key, $row) || ($row[$key] !== null && !is_string($row[$key]))) {
            throw SchemaException::invalid(sprintf('Invalid catalog string "%s".', $key));
        }

        return $row[$key];
    }

    /**
     * @return array{string,list<string|null>}
     * @throws SchemaException
     */
    private static function query(string $driver, ?string $namespace, string $table, string $identity): array
    {
        return match ($driver) {
            'mysql', 'mariadb' => [
                <<<'SQL'
                SELECT c.table_schema AS namespace_name, c.table_name AS table_name,
                       c.column_name AS column_name, c.ordinal_position AS ordinal_position,
                       c.column_type AS native_type, CASE WHEN c.is_nullable = 'NO' THEN 1 ELSE 0 END AS not_null,
                       c.column_default AS native_default, c.collation_name AS collation_name,
                       CASE WHEN c.extra LIKE '%auto_increment%' THEN 1 ELSE 0 END AS native_identity,
                       CASE WHEN c.generation_expression IS NOT NULL AND c.generation_expression <> '' THEN 1 ELSE 0 END AS generated_flag,
                       NULLIF(c.generation_expression, '') AS generated_expression,
                       c.character_maximum_length AS character_maximum_length,
                       c.character_octet_length AS character_octet_length,
                       c.numeric_precision AS numeric_precision, c.numeric_scale AS numeric_scale
                FROM information_schema.columns AS c
                JOIN information_schema.tables AS t
                  ON t.table_schema = c.table_schema AND t.table_name = c.table_name
                WHERE c.table_schema = COALESCE(?, DATABASE()) AND c.table_name = ?
                  AND t.table_type = 'BASE TABLE'
                ORDER BY c.ordinal_position
                SQL,
                [$namespace, $table],
            ],
            'pgsql' => [
                <<<'SQL'
                SELECT n.nspname AS namespace_name, t.relname AS table_name,
                       c.attname AS column_name, c.attnum AS ordinal_position,
                       pg_catalog.format_type(c.atttypid, c.atttypmod) AS native_type,
                       CASE WHEN c.attnotnull THEN 1 ELSE 0 END AS not_null,
                       CASE WHEN c.attgenerated = '' THEN pg_catalog.pg_get_expr(d.adbin, d.adrelid) ELSE NULL END AS native_default,
                       co.collname AS collation_name, CASE WHEN c.attidentity <> '' THEN 1 ELSE 0 END AS native_identity,
                       CASE WHEN c.attgenerated <> '' THEN 1 ELSE 0 END AS generated_flag,
                       CASE WHEN c.attgenerated <> '' THEN pg_catalog.pg_get_expr(d.adbin, d.adrelid) ELSE NULL END AS generated_expression,
                       i.character_maximum_length AS character_maximum_length,
                       i.character_octet_length AS character_octet_length,
                       i.numeric_precision AS numeric_precision, i.numeric_scale AS numeric_scale
                FROM pg_catalog.pg_class AS t
                JOIN pg_catalog.pg_namespace AS n ON n.oid = t.relnamespace
                JOIN pg_catalog.pg_attribute AS c ON c.attrelid = t.oid
                LEFT JOIN pg_catalog.pg_attrdef AS d ON d.adrelid = t.oid AND d.adnum = c.attnum
                LEFT JOIN pg_catalog.pg_collation AS co ON co.oid = c.attcollation
                LEFT JOIN information_schema.columns AS i
                  ON i.table_catalog = current_database() AND i.table_schema = n.nspname
                 AND i.table_name = t.relname AND i.column_name = c.attname
                WHERE t.oid = pg_catalog.to_regclass(?) AND t.relkind IN ('r', 'p')
                  AND c.attnum > 0 AND NOT c.attisdropped
                ORDER BY c.attnum
                SQL,
                [$identity],
            ],
            'mssql' => [
                <<<'SQL'
                SELECT s.name AS namespace_name, t.name AS table_name,
                       c.name AS column_name, c.column_id AS ordinal_position,
                       ty.name AS native_type, CASE WHEN c.is_nullable = 0 THEN 1 ELSE 0 END AS not_null,
                       d.definition AS native_default, c.collation_name AS collation_name,
                       CASE WHEN c.is_identity = 1 THEN 1 ELSE 0 END AS native_identity,
                       CASE WHEN c.is_computed = 1 THEN 1 ELSE 0 END AS generated_flag,
                       cc.definition AS generated_expression,
                       i.character_maximum_length AS character_maximum_length,
                       i.character_octet_length AS character_octet_length,
                       i.numeric_precision AS numeric_precision, i.numeric_scale AS numeric_scale
                FROM sys.tables AS t
                JOIN sys.schemas AS s ON s.schema_id = t.schema_id
                JOIN sys.columns AS c ON c.object_id = t.object_id
                JOIN sys.types AS ty ON ty.user_type_id = c.user_type_id
                LEFT JOIN sys.default_constraints AS d ON d.object_id = c.default_object_id
                LEFT JOIN sys.computed_columns AS cc ON cc.object_id = c.object_id AND cc.column_id = c.column_id
                LEFT JOIN information_schema.columns AS i
                  ON i.table_catalog = DB_NAME() AND i.table_schema = s.name
                 AND i.table_name = t.name AND i.column_name = c.name
                WHERE t.object_id = OBJECT_ID(?, 'U')
                ORDER BY c.column_id
                SQL,
                [$identity],
            ],
            'sqlite' => [
                <<<'SQL'
                SELECT t.schema AS namespace_name, t.name AS table_name,
                       c.name AS column_name, c.cid + 1 AS ordinal_position,
                       c.type AS native_type, c."notnull" AS not_null, c.dflt_value AS native_default, NULL AS collation_name,
                       CASE WHEN t.wr = 0 AND c.pk = 1 AND upper(c.type) = 'INTEGER'
                            AND NOT EXISTS (
                                SELECT 1 FROM pragma_index_list(t.name, t.schema) AS i WHERE i.origin = 'pk'
                            ) THEN 1 ELSE 0 END AS native_identity,
                       CASE WHEN c.hidden IN (2, 3) THEN 1 ELSE 0 END AS generated_flag,
                       NULL AS generated_expression,
                       NULL AS character_maximum_length, NULL AS character_octet_length,
                       NULL AS numeric_precision, NULL AS numeric_scale
                FROM (
                SQL . SQLiteSchemaDialect::RESOLVED_OBJECT_SQL . <<<'SQL'
                ) AS t CROSS JOIN pragma_table_xinfo(t.name, t.schema) AS c
                WHERE t.type = 'table'
                ORDER BY c.cid
                SQL,
                [$table, $namespace],
            ],
            default => throw SchemaException::unsupported($driver, 'inspect columns'),
        };
    }

    /**
     * @param non-empty-list<ColumnRow> $columns
     * @return non-empty-list<ColumnRow>
     * @throws \Throwable
     */
    private static function sqliteDeclarations(Connection $connection, array $columns): array
    {
        $definition = SQLiteStoredTable::definition($connection, $columns[0]['namespace'], $columns[0]['table']);
        $declarations = SQLiteColumnDeclarations::read($definition);
        foreach ($columns as &$column) {
            $declaration = $declarations['columns'][SQLiteColumnDeclarations::key($column['name'])] ?? null;
            $column['sqliteAutoincrement'] = $column['nativeIdentity'] === true && $declarations['autoincrement'];
            $column['collation'] = $declaration['collation'] ?? null;
            if ($column['generated'] === true) {
                $column['generatedExpression'] = $declaration['generatedExpression'] ?? null;
            }
        }
        unset($column);

        return $columns;
    }
}
