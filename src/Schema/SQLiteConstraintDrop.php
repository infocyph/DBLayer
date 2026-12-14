<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Dialect\SQLiteSchemaDialect;
use PDO;
use Throwable;

/** @internal */
final class SQLiteConstraintDrop
{
    /**
     * @param non-empty-list<string> $statements
     * @param array<int,array{type:string,name:string,to?:string}> $targets
     * @throws Throwable
     */
    public static function execute(Connection $connection, ?string $namespace, string $table, array $statements, array $targets): void
    {
        SchemaWriterTransaction::execute(
            $connection,
            $statements,
            $targets,
            static fn(PDO $writer, array $target): ?array => self::guardedStatement($connection, $writer, $namespace, $table, $target),
        );
    }

    /**
     * @param array{type:string,name:string,to?:string} $target
     * @return array{sql:string,assertOwner:\Closure():void}|null
     * @throws Throwable
     */
    private static function guardedStatement(Connection $connection, PDO $writer, ?string $namespace, string $table, array $target): ?array
    {
        $row = $connection->selectSchemaRows(SQLiteSchemaDialect::RESOLVED_OBJECT_SQL, [$table, $namespace], $writer)[0] ?? [];
        $schema = $row['schema'] ?? null;
        $name = $row['name'] ?? null;
        if (($row['type'] ?? null) !== 'table' || !is_string($schema) || !is_string($name)) {
            throw SchemaException::invalid('Guarded SQLite constraint drop requires an ordinary table.');
        }
        if (in_array($target['type'], ['dropIndex', 'dropUnique'], true)) {
            return SchemaIndexCatalog::guardedMutation($writer, new SQLiteSchemaDialect(), $schema, $name, $target);
        }
        $definition = SQLiteStoredTable::definition($connection, $schema, $name, $writer);
        SQLiteNamedConstraints::assertDropKind($definition, $target['name'], $target['type']);

        return null;
    }
}
