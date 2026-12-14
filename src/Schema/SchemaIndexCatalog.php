<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Dialect\SchemaDialect;
use Infocyph\DBLayer\Schema\Dialect\SchemaDialectRegistry;
use PDO;

/**
 * Native index-member metadata. A member may be an expression rather than a column.
 *
 * @internal
 * @phpstan-type IndexMember array{index:string,ordinal:int,column:?string,unique:bool,primary:bool,included:bool,partial:bool,usable:?bool,prefixLength:?int}
 * @psalm-type IndexMember = array{index:string,ordinal:int,column:?string,unique:bool,primary:bool,included:bool,partial:bool,usable:?bool,prefixLength:?int}
 * @phpstan-type SemanticMember array{index:string,ordinal:int,column:?string,unique:bool,primary:bool,included:bool,partial:bool,usable:?bool,prefixLength:?int,collation:?string,descending:?bool,origin:?string}
 * @psalm-type SemanticMember = array{index:string,ordinal:int,column:?string,unique:bool,primary:bool,included:bool,partial:bool,usable:?bool,prefixLength:?int,collation:?string,descending:?bool,origin:?string}
 */
final class SchemaIndexCatalog
{
    /**
     * Build the qualified DDL and recheck ownership on the writer immediately before execution.
     *
     * @param array{type:string,name:string,to?:string} $target
     * @return array{sql:string,assertOwner:\Closure():void}
     * @throws SchemaException
     */
    public static function guardedMutation(PDO $writer, SchemaDialect $dialect, string $namespace, string $table, array $target, ?string $oid = null): array
    {
        $physical = $namespace . '.' . $table;
        $name = $target['name'];
        $sql = $target['type'] === 'renameIndex'
            ? $dialect->compileRenameIndex($physical, $name, $target['to'] ?? '')
            : $dialect->compileDropIndex($physical, $name);
        $parts = explode('.', $name);
        $index = end($parts);
        [$lookup, $bindings] = $oid !== null
            ? [
                'SELECT 1 FROM pg_catalog.pg_index WHERE indrelid = CAST(? AS oid) AND indrelid = pg_catalog.to_regclass(?) AND indexrelid = pg_catalog.to_regclass(?)',
                [$oid, $dialect->wrap($physical), $dialect->wrap($namespace . '.' . $index)],
            ]
            : [
                'SELECT 1 FROM ' . $dialect->wrap($namespace) . '.sqlite_schema WHERE type = \'index\' AND tbl_name = ? COLLATE NOCASE AND name = ? COLLATE NOCASE',
                [$table, $index],
            ];

        return [
            'sql' => $sql,
            'assertOwner' => static function () use ($writer, $lookup, $bindings, $name): void {
                $statement = $writer->prepare($lookup);
                if ($statement === false) {
                    throw SchemaException::invalid('Cannot prepare native index ownership check.');
                }

                try {
                    if (!$statement->execute($bindings) || $statement->fetchColumn() === false) {
                        throw SchemaException::invalid('Index does not belong to the requested table: ' . $name);
                    }
                } finally {
                    $statement->closeCursor();
                }
            },
        ];
    }

    /**
     * @return list<string>
     * @throws \Throwable
     */
    public static function primaryColumns(Connection $connection, string $namespace, string $table): array
    {
        if ($connection->getDriverName() === 'sqlite') {
            $rows = $connection->selectSchemaRows(
                'SELECT name AS column_name FROM pragma_table_xinfo(?, ?) WHERE pk > 0 ORDER BY pk',
                [$table, $namespace],
            );

            return array_map(static fn(array $row): string => self::primaryColumnName($row['column_name'] ?? null), $rows);
        }
        $members = self::read($connection, $namespace, $table);
        $columns = [];
        foreach ($members as $member) {
            if ($member['primary'] && !$member['included']) {
                $columns[] = self::primaryColumnName($member['column']);
            }
        }

        return $columns;
    }

    /**
     * @return list<IndexMember>
     * @throws \Throwable
     */
    public static function read(Connection $connection, string $namespace, string $table): array
    {
        $driver = $connection->getDriverName();
        $identity = SchemaDialectRegistry::resolve($driver)->wrap($namespace . '.' . $table);
        [$sql, $bindings] = self::query($driver, $namespace, $table, $identity);

        return array_map(self::normalize(...), $connection->selectSchemaRows($sql, $bindings));
    }

    /**
     * Read native physical index semantics without changing the structural API.
     *
     * @return list<SemanticMember>
     * @throws \Throwable
     */
    public static function readSemantics(Connection $connection, string $namespace, string $table): array
    {
        $driver = $connection->getDriverName();
        if ($driver !== 'sqlite') {
            throw SchemaException::unsupported($driver, 'inspect index semantics');
        }
        [$sql, $bindings] = self::sqliteQuery($namespace, $table, true);

        return array_map(self::normalizeSemantics(...), $connection->selectSchemaRows($sql, $bindings));
    }

    /**
     * @param array<string,mixed> $row
     * @return SemanticMember
     * @throws SchemaException
     */
    private static function normalizeSemantics(array $row): array
    {
        return self::normalize($row) + [
            'collation' => SchemaCatalogValue::nullableString($row, 'index_collation'),
            'descending' => SchemaCatalogValue::nullableFlag($row, 'descending_flag'),
            'origin' => SchemaCatalogValue::nullableString($row, 'index_origin'),
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @throws SchemaException
     */
    private static function flag(array $row, string $key): bool
    {
        $value = $row[$key] ?? null;
        if (!in_array($value, [0, 1, '0', '1'], true)) {
            throw SchemaException::invalid('Invalid index catalog flag: ' . $key);
        }

        return $value === 1 || $value === '1';
    }

    /**
     * @param array<string,mixed> $row
     * @return IndexMember
     * @throws SchemaException
     */
    private static function normalize(array $row): array
    {
        $name = $row['index_name'] ?? null;
        $column = $row['column_name'] ?? null;
        $ordinal = filter_var($row['member_ordinal'] ?? null, FILTER_VALIDATE_INT);
        $prefix = self::prefixLength($row);
        if (!is_string($name) || $name === '' || !array_key_exists('column_name', $row)
            || ($column !== null && !is_string($column)) || $ordinal === false || $ordinal < 1
            || !array_key_exists('usable_flag', $row)) {
            throw SchemaException::invalid('Incomplete index member metadata.');
        }

        return [
            'index' => $name,
            'ordinal' => $ordinal,
            'column' => $column,
            'unique' => self::flag($row, 'unique_flag'),
            'primary' => self::flag($row, 'primary_flag'),
            'included' => self::flag($row, 'included_flag'),
            'partial' => self::flag($row, 'partial_flag'),
            'usable' => $row['usable_flag'] === null ? null : self::flag($row, 'usable_flag'),
            'prefixLength' => $prefix,
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @throws SchemaException
     */
    private static function prefixLength(array $row): ?int
    {
        if (!array_key_exists('prefix_length', $row)) {
            throw SchemaException::invalid('Missing index prefix metadata.');
        }
        if ($row['prefix_length'] === null) {
            return null;
        }
        $value = filter_var($row['prefix_length'], FILTER_VALIDATE_INT);
        if ($value === false || $value < 1) {
            throw SchemaException::invalid('Invalid index prefix length.');
        }

        return $value;
    }

    /** @throws SchemaException */
    private static function primaryColumnName(mixed $name): string
    {
        if (!is_string($name) || $name === '') {
            throw SchemaException::invalid('Incomplete primary key column metadata.');
        }

        return $name;
    }

    /**
     * @return array{string,list<string>}
     * @throws SchemaException
     */
    private static function query(string $driver, string $namespace, string $table, string $identity): array
    {
        return match ($driver) {
            'mysql', 'mariadb' => [
                <<<'SQL'
                SELECT index_name AS index_name, seq_in_index AS member_ordinal, column_name AS column_name,
                       CASE WHEN non_unique = 0 THEN 1 ELSE 0 END AS unique_flag,
                       CASE WHEN index_name = 'PRIMARY' THEN 1 ELSE 0 END AS primary_flag,
                       0 AS included_flag, 0 AS partial_flag, NULL AS usable_flag,
                       sub_part AS prefix_length
                FROM information_schema.statistics
                WHERE table_schema = ? AND table_name = ?
                ORDER BY index_name, seq_in_index
                SQL,
                [$namespace, $table],
            ],
            'pgsql' => [
                <<<'SQL'
                SELECT idx.relname AS index_name, k.ord AS member_ordinal, a.attname AS column_name,
                       CASE WHEN i.indisunique THEN 1 ELSE 0 END AS unique_flag,
                       CASE WHEN i.indisprimary THEN 1 ELSE 0 END AS primary_flag,
                       CASE WHEN k.ord > i.indnkeyatts THEN 1 ELSE 0 END AS included_flag,
                       CASE WHEN i.indpred IS NOT NULL THEN 1 ELSE 0 END AS partial_flag,
                       CASE WHEN i.indisvalid AND i.indisready AND i.indislive THEN 1 ELSE 0 END AS usable_flag,
                       NULL AS prefix_length
                FROM pg_catalog.pg_index AS i
                JOIN pg_catalog.pg_class AS idx ON idx.oid = i.indexrelid
                CROSS JOIN LATERAL unnest(i.indkey) WITH ORDINALITY AS k(attnum, ord)
                LEFT JOIN pg_catalog.pg_attribute AS a ON a.attrelid = i.indrelid AND a.attnum = k.attnum
                WHERE i.indrelid = pg_catalog.to_regclass(?)
                ORDER BY idx.relname, k.ord
                SQL,
                [$identity],
            ],
            'mssql' => [
                <<<'SQL'
                SELECT i.name AS index_name,
                       CASE WHEN ic.key_ordinal > 0 THEN ic.key_ordinal ELSE ic.index_column_id END AS member_ordinal,
                       c.name AS column_name,
                       CASE WHEN i.is_unique = 1 THEN 1 ELSE 0 END AS unique_flag,
                       CASE WHEN i.is_primary_key = 1 THEN 1 ELSE 0 END AS primary_flag,
                       CASE WHEN ic.is_included_column = 1 THEN 1 ELSE 0 END AS included_flag,
                       CASE WHEN i.has_filter = 1 THEN 1 ELSE 0 END AS partial_flag,
                       CASE WHEN i.is_disabled = 0 AND i.is_hypothetical = 0 THEN 1 ELSE 0 END AS usable_flag,
                       NULL AS prefix_length
                FROM sys.indexes AS i
                JOIN sys.index_columns AS ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id
                LEFT JOIN sys.columns AS c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
                WHERE i.object_id = OBJECT_ID(?, 'U') AND i.index_id > 0
                ORDER BY i.name, ic.is_included_column, member_ordinal, ic.index_column_id
                SQL,
                [$identity],
            ],
            'sqlite' => self::sqliteQuery($namespace, $table),
            default => throw SchemaException::unsupported($driver, 'inspect index columns'),
        };
    }

    /** @return array{string,list<string>} */
    private static function sqliteQuery(string $namespace, string $table, bool $semantics = false): array
    {
        $sql = <<<'SQL'
            SELECT i.name AS index_name, c.seqno + 1 AS member_ordinal, c.name AS column_name,
                   i."unique" AS unique_flag, CASE WHEN i.origin = 'pk' THEN 1 ELSE 0 END AS primary_flag,
                   0 AS included_flag, i.partial AS partial_flag, NULL AS usable_flag,
                   NULL AS prefix_length
            SQL;
        if ($semantics) {
            $sql .= ', c.coll AS index_collation, c.desc AS descending_flag, i.origin AS index_origin';
        }
        $sql .= <<<'SQL'

            FROM pragma_index_list(?, ?) AS i
            CROSS JOIN pragma_index_xinfo(i.name, ?) AS c
            WHERE c."key" = 1
            ORDER BY i.name, c.seqno
            SQL;

        return [$sql, [$table, $namespace, $namespace]];
    }
}
