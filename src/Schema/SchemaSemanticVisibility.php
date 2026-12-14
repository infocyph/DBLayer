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
     * SQL Server can hide definitions even when ordinary column metadata is visible.
     * Require object-level definition visibility before treating the catalog as complete.
     *
     * @throws \Throwable
     */
    public static function assertComplete(Connection $connection, string $namespace, string $table, PDO $writer): void
    {
        if ($connection->getDriverName() !== 'mssql') {
            return;
        }
        $identity = SchemaDialectRegistry::resolve('mssql')->wrap($namespace . '.' . $table);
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
