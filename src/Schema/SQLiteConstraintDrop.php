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
     * @param array<int,array{type:string,name:string}> $targets
     * @throws Throwable
     */
    public static function execute(Connection $connection, ?string $namespace, string $table, array $statements, array $targets): void
    {
        SchemaWriterTransaction::execute($connection, static function (PDO $writer, \stdClass $token) use ($connection, $namespace, $table, $statements, $targets): void {
            foreach ($statements as $index => $statement) {
                SchemaWriterTransaction::assertWriter($connection, $writer, $token);
                if (isset($targets[$index])) {
                    self::assertKind($connection, $writer, $namespace, $table, $targets[$index]);
                }
                SchemaWriterTransaction::assertWriter($connection, $writer, $token);
                $connection->executePinnedSchemaStatement($statement, $writer);
            }
        });
    }

    /**
     * @param array{type:string,name:string} $target
     * @throws Throwable
     */
    private static function assertKind(Connection $connection, PDO $writer, ?string $namespace, string $table, array $target): void
    {
        $row = $connection->selectSchemaRows(SQLiteSchemaDialect::RESOLVED_OBJECT_SQL, [$table, $namespace], $writer)[0] ?? [];
        $schema = $row['schema'] ?? null;
        $name = $row['name'] ?? null;
        if (($row['type'] ?? null) !== 'table' || !is_string($schema) || !is_string($name)) {
            throw SchemaException::invalid('Guarded SQLite constraint drop requires an ordinary table.');
        }
        $definition = SQLiteStoredTable::definition($connection, $schema, $name, $writer);
        SQLiteNamedConstraints::assertDropKind($definition, $target['name'], $target['type']);
    }
}
