<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\MigrationException;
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
        $originalLevel = $connection->managedTransactionLevel();
        if ($originalLevel === 0 && $connection->hasActiveNativeTransaction()) {
            throw SchemaException::invalid('Guarded SQLite constraint drops require a managed transaction.');
        }
        $writer = $connection->getPdo();

        try {
            $connection->begin();
            foreach ($statements as $index => $statement) {
                self::assertWriter($connection, $writer);
                if (isset($targets[$index])) {
                    self::assertKind($connection, $writer, $namespace, $table, $targets[$index]);
                }
                self::assertWriter($connection, $writer);
                $connection->executePinnedSchemaStatement($statement, $writer);
            }
            self::assertWriter($connection, $writer);
            $connection->commitTransaction();
        } catch (Throwable $primary) {
            try {
                self::rollbackOwnedLevel($connection, $writer, $originalLevel);
            } catch (Throwable $cleanup) {
                throw MigrationException::cleanupAlsoFailed($primary, $cleanup);
            }

            throw $primary;
        }
    }

    /**
     * Guard commands using their compiled statement offsets. Alter commands
     * are emitted after column, index and new constraint statements.
     *
     * @param non-empty-list<string> $statements
     * @param list<array{type:string,from?:string,to?:string,name?:string}> $commands
     * @return array<int,array{type:string,name:string}>
     */
    public static function targets(array $statements, array $commands): array
    {
        $offset = count($statements) - count($commands);
        $targets = [];
        foreach ($commands as $index => $command) {
            if (in_array($command['type'], ['dropCheck', 'dropForeign'], true)) {
                $targets[$offset + $index] = ['type' => $command['type'], 'name' => $command['name'] ?? ''];
            }
        }

        return $targets;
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

    /** @throws Throwable */
    private static function assertWriter(Connection $connection, PDO $writer): void
    {
        if (!$connection->isConnected() || $connection->getPdo() !== $writer || !$writer->inTransaction()) {
            throw SchemaException::invalid('Guarded SQLite constraint drop lost its transaction writer.');
        }
    }

    /** @throws Throwable */
    private static function rollbackOwnedLevel(Connection $connection, PDO $writer, int $originalLevel): void
    {
        $level = $connection->managedTransactionLevel();
        if ($level === $originalLevel) {
            return;
        }
        if ($level !== $originalLevel + 1) {
            throw SchemaException::invalid('Guarded SQLite constraint drop lost transaction level ownership.');
        }
        self::assertWriter($connection, $writer);
        $connection->rollbackTransaction();
    }
}
