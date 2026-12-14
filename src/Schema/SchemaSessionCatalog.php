<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\SchemaException;
use PDO;

/**
 * Session-level controls, independent of individual constraint definitions.
 *
 * @internal
 */
final class SchemaSessionCatalog
{
    /**
     * @return array{foreignKeyChecks:?bool,checkConstraints:?bool,uniqueChecks:?bool,originTriggers:?bool}
     * @throws \Throwable
     */
    public static function read(Connection $connection, ?PDO $writer = null): array
    {
        $sql = match ($connection->getDriverName()) {
            'mysql' => 'SELECT @@SESSION.foreign_key_checks AS fk_flag, NULL AS check_flag, @@SESSION.unique_checks AS unique_flag, NULL AS origin_flag',
            'mariadb' => 'SELECT @@SESSION.foreign_key_checks AS fk_flag, @@SESSION.check_constraint_checks AS check_flag, @@SESSION.unique_checks AS unique_flag, NULL AS origin_flag',
            'pgsql' => "SELECT NULL AS fk_flag, NULL AS check_flag, NULL AS unique_flag, CASE WHEN current_setting('session_replication_role') IN ('origin', 'local') THEN 1 ELSE 0 END AS origin_flag",
            'sqlite' => 'SELECT foreign_keys AS fk_flag, CASE WHEN ignore_check_constraints = 0 THEN 1 ELSE 0 END AS check_flag, NULL AS unique_flag, NULL AS origin_flag FROM pragma_foreign_keys CROSS JOIN pragma_ignore_check_constraints',
            'mssql' => 'SELECT NULL AS fk_flag, NULL AS check_flag, NULL AS unique_flag, NULL AS origin_flag',
            default => throw SchemaException::unsupported($connection->getDriverName(), 'inspect session integrity'),
        };
        $rows = $connection->selectSchemaRows($sql, [], $writer);
        if (count($rows) !== 1) {
            throw SchemaException::invalid('Expected one native session integrity row.');
        }

        return [
            'foreignKeyChecks' => SchemaCatalogValue::nullableFlag($rows[0], 'fk_flag'),
            'checkConstraints' => SchemaCatalogValue::nullableFlag($rows[0], 'check_flag'),
            'uniqueChecks' => SchemaCatalogValue::nullableFlag($rows[0], 'unique_flag'),
            'originTriggers' => SchemaCatalogValue::nullableFlag($rows[0], 'origin_flag'),
        ];
    }
}
