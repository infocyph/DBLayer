<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Dialect\SchemaDialectRegistry;

/**
 * Authoritative ordinary-table column catalog reads.
 *
 * @internal
 * @phpstan-type ColumnRow array{namespace:string,table:string,name:string,ordinal:int,nativeType:string,declaredNotNull:bool,nativeDefault:?string}
 * @psalm-type ColumnRow = array{namespace:string,table:string,name:string,ordinal:int,nativeType:string,declaredNotNull:bool,nativeDefault:?string}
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

        return array_map(self::normalize(...), $rows);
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
        ];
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
                       c.column_default AS native_default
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
                       pg_catalog.pg_get_expr(d.adbin, d.adrelid) AS native_default
                FROM pg_catalog.pg_class AS t
                JOIN pg_catalog.pg_namespace AS n ON n.oid = t.relnamespace
                JOIN pg_catalog.pg_attribute AS c ON c.attrelid = t.oid
                LEFT JOIN pg_catalog.pg_attrdef AS d ON d.adrelid = t.oid AND d.adnum = c.attnum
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
                       d.definition AS native_default
                FROM sys.tables AS t
                JOIN sys.schemas AS s ON s.schema_id = t.schema_id
                JOIN sys.columns AS c ON c.object_id = t.object_id
                JOIN sys.types AS ty ON ty.user_type_id = c.user_type_id
                LEFT JOIN sys.default_constraints AS d ON d.object_id = c.default_object_id
                WHERE t.object_id = OBJECT_ID(?, 'U')
                ORDER BY c.column_id
                SQL,
                [$identity],
            ],
            'sqlite' => [
                <<<'SQL'
                SELECT t.schema AS namespace_name, t.name AS table_name,
                       c.name AS column_name, c.cid + 1 AS ordinal_position,
                       c.type AS native_type, c."notnull" AS not_null, c.dflt_value AS native_default
                FROM pragma_table_list AS t, pragma_table_xinfo(?, ?) AS c
                WHERE t.schema = ? AND t.name = ? COLLATE NOCASE AND t.type = 'table'
                ORDER BY c.cid
                SQL,
                [$table, $namespace ?? 'main', $namespace ?? 'main', $table],
            ],
            default => throw SchemaException::unsupported($driver, 'inspect columns'),
        };
    }
}
