<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Dialect\SchemaDialectRegistry;
use PDO;

/**
 * Plan only visible foreign key preparation within the explicit reset set.
 *
 * @internal
 */
final readonly class SchemaResetDependencies
{
    /**
     * @param list<string> $targets
     * @param list<array<string,mixed>> $rows
     * @return list<string>
     * @throws SchemaException
     */
    public static function plan(string $driver, array $targets, array $rows): array
    {
        $selected = array_fill_keys($targets, true);
        $dialect = SchemaDialectRegistry::resolve($driver);
        $statements = [];
        foreach ($rows as $row) {
            $source = self::identity($row, 'source');
            $target = self::identity($row, 'target');
            if (isset($selected[$target]) && !isset($selected[$source])) {
                throw SchemaException::invalid('Bulk schema reset has an incoming foreign key from outside the selected tables.');
            }
            if ($driver === 'mssql' && isset($selected[$source])) {
                $name = self::identifier($row['constraint_name'] ?? null);
                $statements[] = $dialect->compileDropForeign($source, $name);
            }
        }

        return $statements;
    }

    /**
     * @param list<string> $targets
     * @return list<string>
     * @throws \Throwable
     */
    public static function prepare(Connection $connection, array $targets, ?PDO $writer = null): array
    {
        $driver = $connection->getDriverName();
        $query = match ($driver) {
            'mysql', 'mariadb' => [
                'SELECT constraint_schema AS source_namespace, table_name AS source_table, constraint_name AS constraint_name, unique_constraint_schema AS target_namespace, referenced_table_name AS target_table FROM information_schema.referential_constraints WHERE unique_constraint_schema = ?',
                [$connection->getDatabaseName()],
            ],
            'mssql' => [
                'SELECT s.name AS source_namespace, t.name AS source_table, f.name AS constraint_name, rs.name AS target_namespace, rt.name AS target_table FROM sys.foreign_keys AS f JOIN sys.tables AS t ON t.object_id = f.parent_object_id JOIN sys.schemas AS s ON s.schema_id = t.schema_id JOIN sys.tables AS rt ON rt.object_id = f.referenced_object_id JOIN sys.schemas AS rs ON rs.schema_id = rt.schema_id',
                [],
            ],
            default => null,
        };
        if ($query === null) {
            return [];
        }
        $rows = $connection->selectSchemaRows($query[0], $query[1], $writer);

        return self::plan($driver, $targets, $rows);
    }

    /** @throws SchemaException */
    private static function identifier(mixed $value): string
    {
        if (!is_string($value)) {
            throw SchemaException::invalid('Incomplete reset foreign key metadata.');
        }
        Blueprint::assertUnqualifiedIdentifier($value);

        return $value;
    }

    /**
     * @param array<string,mixed> $row
     * @throws SchemaException
     */
    private static function identity(array $row, string $side): string
    {
        return self::identifier($row[$side . '_namespace'] ?? null) . '.' . self::identifier($row[$side . '_table'] ?? null);
    }
}
