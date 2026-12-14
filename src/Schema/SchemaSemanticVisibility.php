<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Dialect\SchemaDialectRegistry;
use PDO;

/** @internal */
final class SchemaSemanticVisibility
{
    /**
     * Require complete, unambiguous native object visibility on the original writer.
     *
     * @param array{?string,string} $requested
     * @param array{string,string} $resolved
     * @throws \Throwable
     */
    public static function assertComplete(Connection $connection, array $requested, array $resolved, PDO $writer): void
    {
        $driver = $connection->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            self::assertMySqlTable($connection, $requested, $resolved, $writer);
        } elseif ($driver === 'mssql') {
            self::assertSqlServerTable($connection, $resolved, $writer);
        }
    }

    /**
     * Reject case-ambiguous information_schema lookups and temporary shadows.
     *
     * @param array{?string,string} $requested
     * @param array{string,string} $resolved
     * @throws \Throwable
     */
    private static function assertMySqlTable(Connection $connection, array $requested, array $resolved, PDO $writer): void
    {
        $namespace = $requested[0] ?? $connection->mysqlSchemaNamespace($writer);
        if ([$namespace, $requested[1]] !== $resolved) {
            throw SchemaException::invalid('Native semantic inspection requires exact MySQL-family table identity.');
        }
        Blueprint::assertUnqualifiedIdentifier($resolved[0]);
        Blueprint::assertUnqualifiedIdentifier($resolved[1]);
        $identity = SchemaDialectRegistry::resolve($connection->getDriverName())->wrap(implode('.', $resolved));
        $statement = $writer->query('SHOW CREATE TABLE ' . $identity);
        if ($statement === false) {
            throw SchemaException::invalid('Cannot inspect the resolved native table definition.');
        }

        try {
            $row = $statement->fetch(PDO::FETCH_NUM);
            $definition = is_array($row) ? ($row[1] ?? null) : null;
            if (!is_string($definition) || !str_starts_with($definition, 'CREATE TABLE ')) {
                throw SchemaException::invalid('Native semantic inspection requires a permanent table without a temporary shadow.');
            }
        } finally {
            $statement->closeCursor();
        }
    }

    /**
     * SQL Server can hide definitions even when ordinary column metadata is visible.
     *
     * @param array{string,string} $resolved
     * @throws \Throwable
     */
    private static function assertSqlServerTable(Connection $connection, array $resolved, PDO $writer): void
    {
        $identity = SchemaDialectRegistry::resolve('mssql')->wrap(implode('.', $resolved));
        $rows = $connection->selectSchemaRows(
            "SELECT HAS_PERMS_BY_NAME(?, 'OBJECT', 'VIEW DEFINITION') AS visible_flag",
            [$identity],
            $writer,
        );
        if (count($rows) !== 1 || SchemaCatalogValue::nullableFlag($rows[0], 'visible_flag') !== true) {
            throw SchemaException::invalid('Complete native schema definition visibility is required.');
        }
    }
}
