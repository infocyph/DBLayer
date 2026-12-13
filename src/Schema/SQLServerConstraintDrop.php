<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Dialect\SQLServerSchemaDialect;
use PDO;
use Throwable;

/** @internal */
final class SQLServerConstraintDrop
{
    /**
     * @param non-empty-list<string> $statements
     * @param array<int,array{type:string,name:string}> $targets
     * @throws Throwable
     */
    public static function execute(Connection $connection, string $table, array $statements, array $targets): void
    {
        SchemaWriterTransaction::execute($connection, static function (PDO $writer, \stdClass $token) use ($connection, $table, $statements, $targets): void {
            self::assertIsolation($connection, $writer);
            foreach ($statements as $index => $statement) {
                SchemaWriterTransaction::assertWriter($connection, $writer, $token);
                if (isset($targets[$index])) {
                    $statement = self::guardedStatement($connection, $writer, $table, $targets[$index]);
                }
                SchemaWriterTransaction::assertWriter($connection, $writer, $token);
                $connection->executePinnedSchemaStatement($statement, $writer);
            }
        });
    }

    /** @throws Throwable */
    private static function assertIsolation(Connection $connection, PDO $writer): void
    {
        $rows = $connection->selectSchemaRows('SELECT transaction_isolation_level AS isolation_level FROM sys.dm_exec_sessions WHERE session_id = @@SPID', [], $writer);
        if (!in_array($rows[0]['isolation_level'] ?? null, [2, '2'], true)) {
            throw SchemaException::invalid('Guarded SQL Server constraint drops require READ COMMITTED isolation.');
        }
    }

    /**
     * @param array{type:string,name:string} $target
     * @throws Throwable
     */
    private static function assertKind(Connection $connection, PDO $writer, string $identity, array $target): void
    {
        $rows = $connection->selectSchemaRows(
            "SELECT RTRIM(type) AS constraint_kind FROM sys.objects WHERE parent_object_id = OBJECT_ID(?, 'U') AND name = ?",
            [$identity, $target['name']],
            $writer,
        );
        $kind = match ($target['type']) {
            'dropCheck' => 'C',
            'dropForeign' => 'F',
            'dropPrimary' => 'PK',
            default => throw SchemaException::invalid('Unsupported guarded SQL Server constraint drop.'),
        };
        if (count($rows) !== 1 || ($rows[0]['constraint_kind'] ?? null) !== $kind) {
            throw SchemaException::invalid('SQL Server constraint name is missing, ambiguous or belongs to another kind: ' . $target['name']);
        }
    }

    /**
     * @param array{type:string,name:string} $target
     * @throws Throwable
     */
    private static function guardedStatement(Connection $connection, PDO $writer, string $table, array $target): string
    {
        $dialect = new SQLServerSchemaDialect();
        $resolved = self::resolveTable($connection, $writer, $dialect->wrap($table));
        $physical = $resolved['namespace'] . '.' . $resolved['table'];
        $identity = $dialect->wrap($physical);
        $connection->selectSchemaRows('SELECT TOP (1) 1 AS lock_probe FROM ' . $identity . ' WITH (TABLOCKX, HOLDLOCK)', [], $writer);
        if (self::resolveTable($connection, $writer, $identity) !== $resolved) {
            throw SchemaException::invalid('SQL Server constraint drop table changed while acquiring its lock.');
        }
        if ($target['type'] === 'dropPrimary' && $target['name'] === '') {
            $target['name'] = $dialect->defaultPrimaryName($table);
        }
        self::assertKind($connection, $writer, $identity, $target);

        return match ($target['type']) {
            'dropCheck' => $dialect->compileDropCheck($physical, $target['name']),
            'dropForeign' => $dialect->compileDropForeign($physical, $target['name']),
            'dropPrimary' => $dialect->compileDropPrimary($physical, $target['name']),
            default => throw SchemaException::invalid('Unsupported guarded SQL Server constraint drop.'),
        };
    }

    /**
     * @return array{namespace:string,table:string,oid:string}
     * @throws Throwable
     */
    private static function resolveTable(Connection $connection, PDO $writer, string $identity): array
    {
        $rows = $connection->selectSchemaRows(
            "SELECT s.name AS namespace_name, t.name AS table_name, CONVERT(varchar(32), t.object_id) AS relation_oid FROM sys.tables AS t JOIN sys.schemas AS s ON s.schema_id = t.schema_id WHERE t.object_id = OBJECT_ID(?, 'U') AND t.is_memory_optimized = 0",
            [$identity],
            $writer,
        );
        $namespace = $rows[0]['namespace_name'] ?? null;
        $table = $rows[0]['table_name'] ?? null;
        $oid = $rows[0]['relation_oid'] ?? null;
        if (count($rows) !== 1 || !is_string($namespace) || !is_string($table) || !is_string($oid)) {
            throw SchemaException::invalid('Guarded SQL Server constraint drop requires an ordinary disk-based table.');
        }
        Blueprint::assertUnqualifiedIdentifier($namespace);
        Blueprint::assertUnqualifiedIdentifier($table);

        return ['namespace' => $namespace, 'table' => $table, 'oid' => $oid];
    }
}
