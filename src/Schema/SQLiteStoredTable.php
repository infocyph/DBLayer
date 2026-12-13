<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Dialect\SchemaDialectRegistry;
use PDO;

/** @internal */
final class SQLiteStoredTable
{
    /** @throws \Throwable */
    public static function definition(Connection $connection, string $namespace, string $table, ?PDO $writer = null): string
    {
        $catalog = SchemaDialectRegistry::resolve('sqlite')->wrap($namespace . '.sqlite_schema');
        $rows = $connection->selectSchemaRows(
            'SELECT sql AS definition FROM ' . $catalog . " WHERE type = 'table' AND name = ? COLLATE NOCASE",
            [$table],
            $writer,
        );
        $definition = $rows[0]['definition'] ?? null;
        if (count($rows) !== 1 || !is_string($definition) || $definition === '') {
            throw SchemaException::invalid('SQLite ordinary table definition is absent or unreadable.');
        }

        return $definition;
    }
}
