<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Dialect\SchemaDialectRegistry;
use PDO;

/**
 * Native CHECK expressions and catalog state, not effective session enforcement.
 *
 * @internal
 * @phpstan-type CheckRow array{name:?string,expression:string,enabled:?bool,validated:?bool}
 * @psalm-type CheckRow = array{name:?string,expression:string,enabled:?bool,validated:?bool}
 */
final class SchemaCheckCatalog
{
    /**
     * @return list<CheckRow>
     * @throws \Throwable
     */
    public static function read(Connection $connection, string $namespace, string $table, ?PDO $writer = null): array
    {
        $driver = $connection->getDriverName();
        if ($driver === 'sqlite') {
            return self::readSqlite($connection, $namespace, $table, $writer);
        }
        $identity = SchemaDialectRegistry::resolve($driver)->wrap($namespace . '.' . $table);
        [$sql, $bindings] = self::query($driver, $namespace, $table, $identity);

        return array_map(self::normalize(...), $connection->selectSchemaRows($sql, $bindings, $writer));
    }

    /**
     * Network semantic evidence uses exact table ownership and the pinned writer.
     *
     * @return list<array{name:?string,expression:string,enabled:?bool,validated:?bool,supported:?bool}>
     * @throws \Throwable
     */
    public static function readSemantics(Connection $connection, string $namespace, string $table, PDO $writer): array
    {
        $driver = $connection->getDriverName();
        $identity = SchemaDialectRegistry::resolve($driver)->wrap($namespace . '.' . $table);
        [$sql, $bindings] = self::semanticQuery($driver, $namespace, $table, $identity);

        return array_map(static fn(array $row): array => self::normalize($row) + [
            'supported' => SchemaCatalogValue::nullableFlag($row, 'supported_flag'),
        ], $connection->selectSchemaRows($sql, $bindings, $writer));
    }

    /**
     * @param array<string,mixed> $row
     * @return CheckRow
     * @throws SchemaException
     */
    private static function normalize(array $row): array
    {
        $name = $row['constraint_name'] ?? null;
        $expression = $row['check_expression'] ?? null;
        if (!is_string($name) || $name === '' || !is_string($expression) || $expression === '') {
            throw SchemaException::invalid('Incomplete CHECK constraint catalog metadata.');
        }

        return [
            'name' => $name,
            'expression' => $expression,
            'enabled' => SchemaCatalogValue::nullableFlag($row, 'enabled_flag'),
            'validated' => SchemaCatalogValue::nullableFlag($row, 'validated_flag'),
        ];
    }

    /**
     * @return array{string,list<string>}
     * @throws SchemaException
     */
    private static function query(string $driver, string $namespace, string $table, string $identity): array
    {
        return match ($driver) {
            'mysql' => [
                <<<'SQL'
                SELECT t.constraint_name AS constraint_name, c.check_clause AS check_expression,
                       CASE WHEN t.enforced = 'YES' THEN 1 ELSE 0 END AS enabled_flag,
                       NULL AS validated_flag
                FROM information_schema.table_constraints AS t
                JOIN information_schema.check_constraints AS c
                  ON c.constraint_schema = t.constraint_schema AND c.constraint_name = t.constraint_name
                WHERE t.table_schema = ? AND t.table_name = ? AND t.constraint_type = 'CHECK'
                ORDER BY t.constraint_name
                SQL,
                [$namespace, $table],
            ],
            'mariadb' => [
                <<<'SQL'
                SELECT constraint_name AS constraint_name, check_clause AS check_expression,
                       NULL AS enabled_flag, NULL AS validated_flag
                FROM information_schema.check_constraints
                WHERE constraint_schema = ? AND table_name = ?
                ORDER BY constraint_name
                SQL,
                [$namespace, $table],
            ],
            'pgsql' => [
                <<<'SQL'
                SELECT conname AS constraint_name, pg_catalog.pg_get_constraintdef(oid) AS check_expression,
                       NULL AS enabled_flag, CASE WHEN convalidated THEN 1 ELSE 0 END AS validated_flag
                FROM pg_catalog.pg_constraint
                WHERE contype = 'c' AND conrelid = pg_catalog.to_regclass(?)
                ORDER BY conname
                SQL,
                [$identity],
            ],
            'mssql' => [
                <<<'SQL'
                SELECT name AS constraint_name, definition AS check_expression,
                       CASE WHEN is_disabled = 0 THEN 1 ELSE 0 END AS enabled_flag,
                       CASE WHEN is_not_trusted = 0 THEN 1 ELSE 0 END AS validated_flag
                FROM sys.check_constraints
                WHERE parent_object_id = OBJECT_ID(?, 'U')
                ORDER BY name
                SQL,
                [$identity],
            ],
            default => throw SchemaException::unsupported($driver, 'inspect CHECK constraints without a native definition catalog'),
        };
    }

    /**
     * @return list<CheckRow>
     * @throws \Throwable
     */
    private static function readSqlite(Connection $connection, string $namespace, string $table, ?PDO $writer): array
    {
        return array_map(
            static fn(array $check): array => $check + ['enabled' => null, 'validated' => null],
            SQLiteTableDefinitionScanner::checks(SQLiteStoredTable::definition($connection, $namespace, $table, $writer)),
        );
    }

    /**
     * @return array{string,list<string>}
     * @throws SchemaException
     */
    private static function semanticQuery(string $driver, string $namespace, string $table, string $identity): array
    {
        return match ($driver) {
            'mysql' => [
                <<<'SQL'
                SELECT t.constraint_name AS constraint_name, c.check_clause AS check_expression,
                       CASE WHEN t.enforced = 'YES' THEN 1 WHEN t.enforced = 'NO' THEN 0 ELSE NULL END AS enabled_flag,
                       NULL AS validated_flag, 1 AS supported_flag
                FROM information_schema.table_constraints AS t
                LEFT JOIN information_schema.check_constraints AS c
                  ON CAST(c.constraint_schema AS BINARY) = CAST(t.constraint_schema AS BINARY)
                  AND CAST(c.constraint_name AS BINARY) = CAST(t.constraint_name AS BINARY)
                WHERE CAST(t.table_schema AS BINARY) = CAST(? AS BINARY)
                  AND CAST(t.table_name AS BINARY) = CAST(? AS BINARY) AND t.constraint_type = 'CHECK'
                ORDER BY t.constraint_name
                SQL,
                [$namespace, $table],
            ],
            'mariadb' => [
                <<<'SQL'
                SELECT constraint_name AS constraint_name, check_clause AS check_expression,
                       @@SESSION.check_constraint_checks AS enabled_flag, NULL AS validated_flag, 1 AS supported_flag
                FROM information_schema.check_constraints
                WHERE CAST(constraint_schema AS BINARY) = CAST(? AS BINARY)
                  AND CAST(table_name AS BINARY) = CAST(? AS BINARY)
                ORDER BY constraint_name
                SQL,
                [$namespace, $table],
            ],
            'pgsql' => [
                <<<'SQL'
                SELECT c.conname AS constraint_name, pg_catalog.pg_get_expr(c.conbin, c.conrelid) AS check_expression,
                       CASE WHEN COALESCE(pg_catalog.to_jsonb(c)->>'conenforced', 'true') = 'true' THEN 1 ELSE 0 END AS enabled_flag,
                       CASE WHEN c.convalidated THEN 1 ELSE 0 END AS validated_flag,
                       CASE WHEN EXISTS (
                           SELECT 1 FROM pg_catalog.pg_depend AS d
                           WHERE d.classid = 'pg_catalog.pg_constraint'::regclass AND d.objid = c.oid
                             AND NOT (d.refclassid = 'pg_catalog.pg_class'::regclass AND d.refobjid = c.conrelid)
                       ) THEN 0 ELSE 1 END AS supported_flag
                FROM pg_catalog.pg_constraint AS c
                WHERE c.contype = 'c' AND c.conrelid = pg_catalog.to_regclass(?)
                ORDER BY c.conname
                SQL,
                [$identity],
            ],
            'mssql' => [
                <<<'SQL'
                SELECT name AS constraint_name, definition AS check_expression,
                       CASE WHEN is_disabled = 0 THEN 1 ELSE 0 END AS enabled_flag,
                       CASE WHEN is_not_trusted = 0 THEN 1 ELSE 0 END AS validated_flag,
                       CASE WHEN is_not_for_replication = 0 THEN 1 ELSE 0 END AS supported_flag
                FROM sys.check_constraints
                WHERE parent_object_id = OBJECT_ID(?, 'U')
                ORDER BY name
                SQL,
                [$identity],
            ],
            default => throw SchemaException::unsupported($driver, 'network CHECK semantic inspection'),
        };
    }
}
