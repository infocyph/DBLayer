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
 * @phpstan-import-type ColumnRow from SchemaColumnCatalog
 * @psalm-import-type ColumnRow from SchemaColumnCatalog
 * @phpstan-type IndexMember array{index:string,ordinal:int,column:?string,unique:bool,primary:bool,included:bool,partial:bool,usable:?bool,prefixLength:?int}
 * @psalm-type IndexMember = array{index:string,ordinal:int,column:?string,unique:bool,primary:bool,included:bool,partial:bool,usable:?bool,prefixLength:?int}
 * @phpstan-type SemanticMember array{index:string,ordinal:int,column:?string,unique:bool,primary:bool,included:bool,partial:bool,usable:?bool,prefixLength:?int,collation:?string,collationNamespace:?string,columnCollation:?string,columnCollationNamespace:?string,descending:?bool,nullsFirst:?bool,origin:?string,method:?string,operatorClass:?string,operatorClassNamespace:?string,defaultOperatorClass:?bool,nullsNotDistinct:?bool,visible:?bool,ignoreDuplicateKey:?bool,immediate:?bool,exclusion:?bool,collationMatchesColumn:?bool,operatorClassMatchesColumnType:?bool,storageEngine:?string,uniqueChecks:?bool,columnNotNull:?bool}
 * @psalm-type SemanticMember = array{index:string,ordinal:int,column:?string,unique:bool,primary:bool,included:bool,partial:bool,usable:?bool,prefixLength:?int,collation:?string,collationNamespace:?string,columnCollation:?string,columnCollationNamespace:?string,descending:?bool,nullsFirst:?bool,origin:?string,method:?string,operatorClass:?string,operatorClassNamespace:?string,defaultOperatorClass:?bool,nullsNotDistinct:?bool,visible:?bool,ignoreDuplicateKey:?bool,immediate:?bool,exclusion:?bool,collationMatchesColumn:?bool,operatorClassMatchesColumnType:?bool,storageEngine:?string,uniqueChecks:?bool,columnNotNull:?bool}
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
    public static function primaryColumns(Connection $connection, string $namespace, string $table, ?PDO $writer = null): array
    {
        if ($connection->getDriverName() === 'sqlite') {
            $rows = $connection->selectSchemaRows(
                'SELECT name AS column_name FROM pragma_table_xinfo(?, ?) WHERE pk > 0 ORDER BY pk',
                [$table, $namespace],
                $writer,
            );

            return array_map(static fn(array $row): string => self::primaryColumnName($row['column_name'] ?? null), $rows);
        }
        $members = self::read($connection, $namespace, $table, $writer);
        $columns = [];
        foreach ($members as $member) {
            if ($member['primary'] && !$member['included']) {
                $columns[] = self::primaryColumnName($member['column']);
            }
        }

        return $columns;
    }

    /**
     * Inspect primary-key evidence, including a separately proven SQLite rowid alias.
     *
     * @param non-empty-list<ColumnRow> $columns
     * @return array{columns:list<string>,implicitRowid:bool,members:list<SemanticMember>}
     * @throws \Throwable
     */
    public static function primarySemantics(Connection $connection, array $columns, PDO $writer): array
    {
        $members = array_values(array_filter(
            self::readSemantics($connection, $columns, $writer),
            static fn(array $member): bool => $member['primary'],
        ));
        $keys = [];
        foreach ($members as $member) {
            if (!$member['included']) {
                $keys[] = self::primaryColumnName($member['column']);
            }
        }
        if ($connection->getDriverName() !== 'sqlite') {
            return ['columns' => $keys, 'implicitRowid' => false, 'members' => $members];
        }
        $logical = self::primaryColumns($connection, $columns[0]['namespace'], $columns[0]['table'], $writer);
        $rowid = array_values(array_filter($columns, static fn(array $column): bool => $column['nativeIdentity'] === true));
        if ($members === [] && count($rowid) === 1 && $logical === [$rowid[0]['name']]) {
            return ['columns' => $logical, 'implicitRowid' => true, 'members' => []];
        }
        if ($logical !== $keys || $rowid !== []) {
            throw SchemaException::invalid('Inconsistent SQLite primary key catalog evidence.');
        }

        return ['columns' => $logical, 'implicitRowid' => false, 'members' => $members];
    }

    /**
     * @return list<IndexMember>
     * @throws \Throwable
     */
    public static function read(Connection $connection, string $namespace, string $table, ?PDO $writer = null): array
    {
        $driver = $connection->getDriverName();
        $identity = SchemaDialectRegistry::resolve($driver)->wrap($namespace . '.' . $table);
        [$sql, $bindings] = SchemaIndexQueries::query($driver, $namespace, $table, $identity);

        return array_map(self::normalize(...), $connection->selectSchemaRows($sql, $bindings, $writer));
    }

    /**
     * Read native physical index semantics without changing the structural API.
     *
     * @param non-empty-list<ColumnRow> $columns
     * @return list<SemanticMember>
     * @throws \Throwable
     */
    public static function readSemantics(Connection $connection, array $columns, PDO $writer): array
    {
        $driver = $connection->getDriverName();
        $namespace = $columns[0]['namespace'];
        $table = $columns[0]['table'];
        $identity = SchemaDialectRegistry::resolve($driver)->wrap($namespace . '.' . $table);
        [$sql, $bindings] = SchemaIndexQueries::query($driver, $namespace, $table, $identity, true);
        $members = array_map(self::normalizeSemantics(...), $connection->selectSchemaRows($sql, $bindings, $writer));
        $byName = array_column($columns, null, 'name');
        foreach ($members as &$member) {
            $column = $member['column'] === null ? null : ($byName[$member['column']] ?? null);
            $member['columnNotNull'] = $column['declaredNotNull'] ?? null;
            if ($driver === 'sqlite') {
                $member['columnCollation'] = $column['collation'] ?? null;
                $member['collationMatchesColumn'] = $member['collation'] !== null && $member['columnCollation'] !== null
                    ? strcasecmp($member['collation'], $member['columnCollation']) === 0
                    : null;
            } elseif ($column === null) {
                $member['collationMatchesColumn'] = null;
            }
        }
        unset($member);

        return $members;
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
     * @return SemanticMember
     * @throws SchemaException
     */
    private static function normalizeSemantics(array $row): array
    {
        return self::normalize($row) + [
            'collation' => SchemaCatalogValue::nullableString($row, 'index_collation'),
            'collationNamespace' => SchemaCatalogValue::nullableString($row, 'index_collation_namespace'),
            'columnCollation' => SchemaCatalogValue::nullableString($row, 'column_collation'),
            'columnCollationNamespace' => SchemaCatalogValue::nullableString($row, 'column_collation_namespace'),
            'descending' => SchemaCatalogValue::nullableFlag($row, 'descending_flag'),
            'nullsFirst' => SchemaCatalogValue::nullableFlag($row, 'nulls_first_flag'),
            'origin' => SchemaCatalogValue::nullableString($row, 'index_origin'),
            'method' => SchemaCatalogValue::nullableString($row, 'index_method'),
            'operatorClass' => SchemaCatalogValue::nullableString($row, 'operator_class'),
            'operatorClassNamespace' => SchemaCatalogValue::nullableString($row, 'operator_class_namespace'),
            'defaultOperatorClass' => SchemaCatalogValue::nullableFlag($row, 'default_operator_class_flag'),
            'nullsNotDistinct' => SchemaCatalogValue::nullableFlag($row, 'nulls_not_distinct_flag'),
            'visible' => SchemaCatalogValue::nullableFlag($row, 'visible_flag'),
            'ignoreDuplicateKey' => SchemaCatalogValue::nullableFlag($row, 'ignore_duplicate_key_flag'),
            'immediate' => SchemaCatalogValue::nullableFlag($row, 'immediate_flag'),
            'exclusion' => SchemaCatalogValue::nullableFlag($row, 'exclusion_flag'),
            'collationMatchesColumn' => SchemaCatalogValue::nullableFlag($row, 'collation_matches_column_flag'),
            'operatorClassMatchesColumnType' => SchemaCatalogValue::nullableFlag($row, 'operator_class_matches_column_type_flag'),
            'storageEngine' => SchemaCatalogValue::nullableString($row, 'storage_engine'),
            'uniqueChecks' => SchemaCatalogValue::nullableFlag($row, 'unique_checks_flag'),
            'columnNotNull' => null,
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
}
