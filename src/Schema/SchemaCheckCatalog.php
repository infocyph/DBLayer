<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Dialect\SchemaDialectRegistry;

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
    public static function read(Connection $connection, string $namespace, string $table): array
    {
        $driver = $connection->getDriverName();
        if ($driver === 'sqlite') {
            return self::readSqlite($connection, $namespace, $table);
        }
        $identity = SchemaDialectRegistry::resolve($driver)->wrap($namespace . '.' . $table);
        [$sql, $bindings] = self::query($driver, $namespace, $table, $identity);

        return array_map(self::normalize(...), $connection->selectSchemaRows($sql, $bindings));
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
            throw SchemaException::invalid('Invalid CHECK catalog flag: ' . $key);
        }

        return match ($row[$key]) {
            null => null,
            1, '1' => true,
            default => false,
        };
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
    private static function readSqlite(Connection $connection, string $namespace, string $table): array
    {
        $catalog = SchemaDialectRegistry::resolve('sqlite')->wrap($namespace . '.sqlite_schema');
        $rows = $connection->selectSchemaRows(
            "SELECT sql AS definition FROM " . $catalog . " WHERE type = 'table' AND name = ? COLLATE NOCASE",
            [$table],
        );
        $definition = $rows[0]['definition'] ?? null;
        if (count($rows) !== 1 || !is_string($definition) || $definition === '') {
            throw SchemaException::invalid('SQLite ordinary table definition is absent or unreadable.');
        }

        return array_map(
            static fn(array $check): array => $check + ['enabled' => null, 'validated' => null],
            SQLiteTableDefinitionScanner::checks($definition),
        );
    }
}
