<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Dialect\PostgreSQLSchemaDialect;
use PDO;
use Throwable;

/** @internal */
final class PostgreSQLConstraintDrop
{
    /**
     * @param non-empty-list<string> $statements
     * @param array<int,array{type:string,name:string,to?:string}> $targets
     * @throws Throwable
     */
    public static function execute(Connection $connection, string $table, array $statements, array $targets): void
    {
        SchemaWriterTransaction::execute(
            $connection,
            $statements,
            $targets,
            static fn(PDO $writer, array $target): string|array => self::guardedStatement($connection, $writer, $table, $target),
            static function (PDO $writer) use ($connection): void {
                self::assertIsolation($connection, $writer);
            },
        );
    }

    /** @throws Throwable */
    private static function assertIsolation(Connection $connection, PDO $writer): void
    {
        $rows = $connection->selectSchemaRows("SELECT current_setting('transaction_isolation') AS isolation_level", [], $writer);
        if (!in_array($rows[0]['isolation_level'] ?? null, ['read committed', 'read uncommitted'], true)) {
            throw SchemaException::invalid('Guarded PostgreSQL constraint drops require fresh statement snapshots.');
        }
    }

    /**
     * @param array{type:string,name:string,to?:string} $target
     * @throws Throwable
     */
    private static function assertKind(Connection $connection, PDO $writer, string $identity, array $target): void
    {
        $rows = $connection->selectSchemaRows(
            'SELECT contype AS constraint_kind FROM pg_catalog.pg_constraint WHERE conrelid = pg_catalog.to_regclass(?) AND conname = ?',
            [$identity, $target['name']],
            $writer,
        );
        $kind = match ($target['type']) {
            'dropCheck' => 'c',
            'dropForeign' => 'f',
            'dropPrimary' => 'p',
            default => throw SchemaException::invalid('Unsupported guarded PostgreSQL constraint drop.'),
        };
        if (count($rows) !== 1 || ($rows[0]['constraint_kind'] ?? null) !== $kind) {
            throw SchemaException::invalid('PostgreSQL constraint name is missing, ambiguous or belongs to another kind: ' . $target['name']);
        }
    }

    /**
     * @param array{type:string,name:string,to?:string} $target
     * @return string|array{sql:string,assertOwner:\Closure():void}
     * @throws Throwable
     */
    private static function guardedStatement(Connection $connection, PDO $writer, string $table, array $target): string|array
    {
        $dialect = new PostgreSQLSchemaDialect();
        $resolved = self::resolveTable($connection, $writer, $dialect->wrap($table));
        $physical = $resolved['namespace'] . '.' . $resolved['table'];
        $identity = $dialect->wrap($physical);
        $connection->executePinnedSchemaStatement('LOCK TABLE ' . $identity . ' IN ACCESS EXCLUSIVE MODE', $writer);
        if (self::resolveTable($connection, $writer, $identity) !== $resolved) {
            throw SchemaException::invalid('PostgreSQL constraint drop table changed while acquiring its lock.');
        }
        if (in_array($target['type'], ['dropIndex', 'dropUnique', 'renameIndex'], true)) {
            return SchemaIndexCatalog::guardedMutation($writer, $dialect, $resolved['namespace'], $resolved['table'], $target, $resolved['oid']);
        }
        if ($target['type'] === 'dropPrimary' && $target['name'] === '') {
            $target['name'] = $resolved['table'] . '_pkey';
        }
        self::assertKind($connection, $writer, $identity, $target);

        return match ($target['type']) {
            'dropCheck' => $dialect->compileDropCheck($physical, $target['name']),
            'dropForeign' => $dialect->compileDropForeign($physical, $target['name']),
            'dropPrimary' => $dialect->compileDropPrimary($physical, $target['name']),
            default => throw SchemaException::invalid('Unsupported guarded PostgreSQL constraint drop.'),
        };
    }

    /**
     * @return array{namespace:string,table:string,oid:string}
     * @throws Throwable
     */
    private static function resolveTable(Connection $connection, PDO $writer, string $identity): array
    {
        $rows = $connection->selectSchemaRows(
            "SELECT n.nspname AS namespace_name, t.relname AS table_name, CAST(t.oid AS text) AS relation_oid FROM pg_catalog.pg_class AS t JOIN pg_catalog.pg_namespace AS n ON n.oid = t.relnamespace WHERE t.oid = pg_catalog.to_regclass(?) AND t.relkind IN ('r', 'p')",
            [$identity],
            $writer,
        );
        $namespace = $rows[0]['namespace_name'] ?? null;
        $table = $rows[0]['table_name'] ?? null;
        $oid = $rows[0]['relation_oid'] ?? null;
        if (count($rows) !== 1 || !is_string($namespace) || !is_string($table) || !is_string($oid)) {
            throw SchemaException::invalid('Guarded PostgreSQL constraint drop requires an ordinary table.');
        }
        Blueprint::assertUnqualifiedIdentifier($namespace);
        Blueprint::assertUnqualifiedIdentifier($table);

        return ['namespace' => $namespace, 'table' => $table, 'oid' => $oid];
    }
}
