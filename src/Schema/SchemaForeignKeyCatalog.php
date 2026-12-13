<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Dialect\SchemaDialectRegistry;

/**
 * Native foreign-key members, preserving order and observable constraint state.
 *
 * @internal
 * @phpstan-type ForeignMember array{id:string,name:?string,ordinal:int,column:string,referencedNamespace:string,referencedTable:string,referencedColumn:?string,onUpdate:string,onDelete:string,enabled:?bool,validated:?bool}
 * @psalm-type ForeignMember = array{id:string,name:?string,ordinal:int,column:string,referencedNamespace:string,referencedTable:string,referencedColumn:?string,onUpdate:string,onDelete:string,enabled:?bool,validated:?bool}
 */
final class SchemaForeignKeyCatalog
{
    /**
     * @return list<ForeignMember>
     * @throws \Throwable
     */
    public static function read(Connection $connection, string $namespace, string $table): array
    {
        $driver = $connection->getDriverName();
        $identity = SchemaDialectRegistry::resolve($driver)->wrap($namespace . '.' . $table);
        [$sql, $bindings] = self::query($driver, $namespace, $table, $identity);

        $members = array_map(self::normalize(...), $connection->selectSchemaRows($sql, $bindings));
        if ($driver === 'sqlite' && $members !== []) {
            $definition = SQLiteStoredTable::definition($connection, $namespace, $table);

            return SQLiteForeignKeyDeclarations::correlate($members, SQLiteForeignKeyDeclarations::read($definition));
        }

        return $members;
    }

    /**
     * @param array<string,mixed> $row
     * @return ForeignMember
     * @throws SchemaException
     */
    private static function normalize(array $row): array
    {
        $ordinal = filter_var($row['member_ordinal'] ?? null, FILTER_VALIDATE_INT);
        if ($ordinal === false || $ordinal < 1) {
            throw SchemaException::invalid('Invalid foreign key member ordinal.');
        }

        return [
            'id' => self::requiredString($row, 'constraint_id'),
            'name' => self::nullableString($row, 'constraint_name'),
            'ordinal' => $ordinal,
            'column' => self::requiredString($row, 'column_name'),
            'referencedNamespace' => self::requiredString($row, 'referenced_namespace'),
            'referencedTable' => self::requiredString($row, 'referenced_table'),
            'referencedColumn' => self::nullableString($row, 'referenced_column'),
            'onUpdate' => self::requiredString($row, 'update_action'),
            'onDelete' => self::requiredString($row, 'delete_action'),
            'enabled' => self::nullableFlag($row, 'enabled_flag'),
            'validated' => self::nullableFlag($row, 'validated_flag'),
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @throws SchemaException
     */
    private static function nullableFlag(array $row, string $key): ?bool
    {
        if (!array_key_exists($key, $row) || !in_array($row[$key], [null, 0, 1, '0', '1'], true)) {
            throw SchemaException::invalid('Invalid foreign key catalog flag: ' . $key);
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
    private static function nullableString(array $row, string $key): ?string
    {
        if (!array_key_exists($key, $row) || ($row[$key] !== null && !is_string($row[$key]))) {
            throw SchemaException::invalid('Invalid foreign key catalog attribute: ' . $key);
        }

        return $row[$key];
    }

    /**
     * @return array{string,list<string>}
     * @throws SchemaException
     */
    private static function query(string $driver, string $namespace, string $table, string $identity): array
    {
        return match ($driver) {
            'mysql', 'mariadb' => [
                <<<'SQL'
                SELECT k.constraint_name AS constraint_id, k.constraint_name AS constraint_name,
                       k.ordinal_position AS member_ordinal, k.column_name AS column_name,
                       k.referenced_table_schema AS referenced_namespace, k.referenced_table_name AS referenced_table,
                       k.referenced_column_name AS referenced_column,
                       r.update_rule AS update_action, r.delete_rule AS delete_action,
                       NULL AS enabled_flag, NULL AS validated_flag
                FROM information_schema.key_column_usage AS k
                JOIN information_schema.referential_constraints AS r
                  ON r.constraint_schema = k.constraint_schema AND r.constraint_name = k.constraint_name
                 AND r.table_name = k.table_name
                WHERE k.table_schema = ? AND k.table_name = ? AND k.referenced_table_name IS NOT NULL
                ORDER BY k.constraint_name, k.ordinal_position
                SQL,
                [$namespace, $table],
            ],
            'pgsql' => [
                <<<'SQL'
                SELECT CAST(f.oid AS text) AS constraint_id, f.conname AS constraint_name,
                       k.ord AS member_ordinal, a.attname AS column_name,
                       n.nspname AS referenced_namespace, t.relname AS referenced_table,
                       b.attname AS referenced_column,
                       CASE f.confupdtype WHEN 'a' THEN 'NO ACTION' WHEN 'r' THEN 'RESTRICT'
                            WHEN 'c' THEN 'CASCADE' WHEN 'n' THEN 'SET NULL' WHEN 'd' THEN 'SET DEFAULT' END AS update_action,
                       CASE f.confdeltype WHEN 'a' THEN 'NO ACTION' WHEN 'r' THEN 'RESTRICT'
                            WHEN 'c' THEN 'CASCADE' WHEN 'n' THEN 'SET NULL' WHEN 'd' THEN 'SET DEFAULT' END AS delete_action,
                       NULL AS enabled_flag, CASE WHEN f.convalidated THEN 1 ELSE 0 END AS validated_flag
                FROM pg_catalog.pg_constraint AS f
                JOIN pg_catalog.pg_class AS t ON t.oid = f.confrelid
                JOIN pg_catalog.pg_namespace AS n ON n.oid = t.relnamespace
                CROSS JOIN LATERAL unnest(f.conkey, f.confkey) WITH ORDINALITY AS k(src, dst, ord)
                JOIN pg_catalog.pg_attribute AS a ON a.attrelid = f.conrelid AND a.attnum = k.src
                JOIN pg_catalog.pg_attribute AS b ON b.attrelid = f.confrelid AND b.attnum = k.dst
                WHERE f.contype = 'f' AND f.conrelid = pg_catalog.to_regclass(?)
                ORDER BY f.conname, f.oid, k.ord
                SQL,
                [$identity],
            ],
            'mssql' => [
                <<<'SQL'
                SELECT CONVERT(varchar(32), f.object_id) AS constraint_id, f.name AS constraint_name,
                       k.constraint_column_id AS member_ordinal, a.name AS column_name,
                       s.name AS referenced_namespace, t.name AS referenced_table, b.name AS referenced_column,
                       REPLACE(f.update_referential_action_desc, '_', ' ') AS update_action,
                       REPLACE(f.delete_referential_action_desc, '_', ' ') AS delete_action,
                       CASE WHEN f.is_disabled = 0 THEN 1 ELSE 0 END AS enabled_flag,
                       CASE WHEN f.is_not_trusted = 0 THEN 1 ELSE 0 END AS validated_flag
                FROM sys.foreign_keys AS f
                JOIN sys.foreign_key_columns AS k ON k.constraint_object_id = f.object_id
                JOIN sys.tables AS t ON t.object_id = f.referenced_object_id
                JOIN sys.schemas AS s ON s.schema_id = t.schema_id
                JOIN sys.columns AS a ON a.object_id = k.parent_object_id AND a.column_id = k.parent_column_id
                JOIN sys.columns AS b ON b.object_id = k.referenced_object_id AND b.column_id = k.referenced_column_id
                WHERE f.parent_object_id = OBJECT_ID(?, 'U')
                ORDER BY f.name, k.constraint_column_id
                SQL,
                [$identity],
            ],
            'sqlite' => [
                <<<'SQL'
                SELECT CAST(f.id AS TEXT) AS constraint_id, NULL AS constraint_name,
                       f.seq + 1 AS member_ordinal, f."from" AS column_name,
                       ? AS referenced_namespace, f."table" AS referenced_table,
                       COALESCE(f."to", p.name) AS referenced_column,
                       f.on_update AS update_action, f.on_delete AS delete_action,
                       NULL AS enabled_flag, NULL AS validated_flag
                FROM pragma_foreign_key_list(?, ?) AS f
                LEFT JOIN pragma_table_xinfo(f."table", ?) AS p
                  ON f."to" IS NULL AND p.pk = f.seq + 1
                 AND (SELECT COUNT(*) FROM pragma_table_xinfo(f."table", ?) WHERE pk > 0)
                     = (SELECT COUNT(*) FROM pragma_foreign_key_list(?, ?) AS g WHERE g.id = f.id)
                ORDER BY f.id, f.seq
                SQL,
                [$namespace, $table, $namespace, $namespace, $namespace, $table, $namespace],
            ],
            default => throw SchemaException::unsupported($driver, 'inspect foreign key columns'),
        };
    }

    /**
     * @param array<string,mixed> $row
     * @throws SchemaException
     */
    private static function requiredString(array $row, string $key): string
    {
        $value = self::nullableString($row, $key);
        if ($value === null || $value === '') {
            throw SchemaException::invalid('Missing foreign key catalog attribute: ' . $key);
        }

        return $value;
    }
}
