<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Exceptions\SchemaException;

/** @internal */
final class SchemaIndexQueries
{
    /**
     * @return array{string,list<string>}
     * @throws SchemaException
     */
    public static function query(string $driver, string $namespace, string $table, string $identity, bool $semantics = false): array
    {
        return match ($driver) {
            'mysql', 'mariadb' => [self::mysql($driver, $semantics), [$namespace, $table]],
            'pgsql' => [self::postgres($semantics), [$identity]],
            'mssql' => [self::sqlServer($semantics), [$identity]],
            'sqlite' => [self::sqlite($semantics), [$table, $namespace, $namespace]],
            default => throw SchemaException::unsupported($driver, 'inspect index columns'),
        };
    }

    private static function mysql(string $driver, bool $semantics): string
    {
        $sql = <<<'SQL'
            SELECT s.index_name AS index_name, s.seq_in_index AS member_ordinal, s.column_name AS column_name,
                   CASE WHEN s.non_unique = 0 THEN 1 ELSE 0 END AS unique_flag,
                   CASE WHEN s.index_name = 'PRIMARY' THEN 1 ELSE 0 END AS primary_flag,
                   0 AS included_flag, 0 AS partial_flag, NULL AS usable_flag,
                   s.sub_part AS prefix_length
            SQL;
        if ($semantics) {
            $visibility = $driver === 'mysql'
                ? "CASE s.is_visible WHEN 'YES' THEN 1 WHEN 'NO' THEN 0 ELSE NULL END"
                : "CASE s.ignored WHEN 'NO' THEN 1 WHEN 'YES' THEN 0 ELSE NULL END";
            $sql .= <<<SQL
                ,
                   c.collation_name AS index_collation,
                   NULL AS index_collation_namespace,
                   c.collation_name AS column_collation,
                   NULL AS column_collation_namespace,
                   CASE s.collation WHEN 'A' THEN 0 WHEN 'D' THEN 1 ELSE NULL END AS descending_flag,
                   NULL AS nulls_first_flag,
                   NULL AS index_origin,
                   s.index_type AS index_method,
                   NULL AS operator_class,
                   NULL AS operator_class_namespace,
                   NULL AS default_operator_class_flag,
                   CASE WHEN s.non_unique = 0 AND s.index_type = 'BTREE' THEN 0 ELSE NULL END AS nulls_not_distinct_flag,
                   {$visibility} AS visible_flag,
                   NULL AS ignore_duplicate_key_flag,
                   NULL AS immediate_flag,
                   NULL AS exclusion_flag,
                   CASE WHEN c.column_name IS NOT NULL AND s.index_type = 'BTREE' THEN 1 ELSE NULL END AS collation_matches_column_flag,
                   NULL AS operator_class_matches_column_type_flag,
                   t.engine AS storage_engine,
                   @@SESSION.unique_checks AS unique_checks_flag
                SQL;
        }
        $sql .= ' FROM information_schema.statistics AS s';
        if ($semantics) {
            $sql .= <<<'SQL'

                LEFT JOIN information_schema.columns AS c ON CAST(c.table_schema AS BINARY) = CAST(s.table_schema AS BINARY)
                    AND CAST(c.table_name AS BINARY) = CAST(s.table_name AS BINARY) AND c.column_name = s.column_name
                LEFT JOIN information_schema.tables AS t ON CAST(t.table_schema AS BINARY) = CAST(s.table_schema AS BINARY)
                    AND CAST(t.table_name AS BINARY) = CAST(s.table_name AS BINARY)
                WHERE CAST(s.table_schema AS BINARY) = CAST(? AS BINARY) AND CAST(s.table_name AS BINARY) = CAST(? AS BINARY)
                SQL;
        } else {
            $sql .= ' WHERE s.table_schema = ? AND s.table_name = ?';
        }

        return $sql . ' ORDER BY s.index_name, s.seq_in_index';
    }

    private static function postgres(bool $semantics): string
    {
        $sql = <<<'SQL'
            SELECT idx.relname AS index_name, k.ord AS member_ordinal, a.attname AS column_name,
                   CASE WHEN i.indisunique THEN 1 ELSE 0 END AS unique_flag,
                   CASE WHEN i.indisprimary THEN 1 ELSE 0 END AS primary_flag,
                   CASE WHEN k.ord > i.indnkeyatts THEN 1 ELSE 0 END AS included_flag,
                   CASE WHEN i.indpred IS NOT NULL THEN 1 ELSE 0 END AS partial_flag,
                   CASE WHEN i.indisvalid AND i.indisready AND i.indislive THEN 1 ELSE 0 END AS usable_flag,
                   NULL AS prefix_length
            SQL;
        if ($semantics) {
            $sql .= <<<'SQL'
                ,
                   co.collname AS index_collation,
                   cn.nspname AS index_collation_namespace,
                   aco.collname AS column_collation,
                   acn.nspname AS column_collation_namespace,
                   CASE WHEN am.amname = 'btree' AND k.ord <= i.indnkeyatts THEN CASE WHEN (i.indoption[(k.ord - 1)::int] & 1) <> 0 THEN 1 ELSE 0 END ELSE NULL END AS descending_flag,
                   CASE WHEN am.amname = 'btree' AND k.ord <= i.indnkeyatts THEN CASE WHEN (i.indoption[(k.ord - 1)::int] & 2) <> 0 THEN 1 ELSE 0 END ELSE NULL END AS nulls_first_flag,
                   NULL AS index_origin,
                   am.amname AS index_method,
                   op.opcname AS operator_class,
                   opn.nspname AS operator_class_namespace,
                   CASE WHEN op.opcdefault THEN 1 WHEN NOT op.opcdefault THEN 0 ELSE NULL END AS default_operator_class_flag,
                   CASE WHEN i.indnullsnotdistinct THEN 1 ELSE 0 END AS nulls_not_distinct_flag,
                   NULL AS visible_flag,
                   NULL AS ignore_duplicate_key_flag,
                   CASE WHEN i.indimmediate THEN 1 ELSE 0 END AS immediate_flag,
                   CASE WHEN i.indisexclusion THEN 1 ELSE 0 END AS exclusion_flag,
                   CASE WHEN a.attnum IS NULL OR k.ord > i.indnkeyatts THEN NULL
                        WHEN i.indcollation[(k.ord - 1)::int] <> a.attcollation THEN 0
                        WHEN a.attcollation = 0 OR (co.oid IS NOT NULL AND aco.oid IS NOT NULL AND cn.oid IS NOT NULL AND acn.oid IS NOT NULL) THEN 1
                        ELSE NULL END AS collation_matches_column_flag,
                   CASE WHEN op.oid IS NULL OR a.attnum IS NULL THEN NULL
                        WHEN op.opcintype = a.atttypid OR (op.opcintype = 'pg_catalog.text'::regtype AND a.atttypid = 'pg_catalog.varchar'::regtype) THEN 1
                        ELSE NULL END AS operator_class_matches_column_type_flag,
                   NULL AS storage_engine,
                   NULL AS unique_checks_flag
                SQL;
        }
        $sql .= <<<'SQL'

            FROM pg_catalog.pg_index AS i
            JOIN pg_catalog.pg_class AS idx ON idx.oid = i.indexrelid
            CROSS JOIN LATERAL unnest(i.indkey) WITH ORDINALITY AS k(attnum, ord)
            LEFT JOIN pg_catalog.pg_attribute AS a ON a.attrelid = i.indrelid AND a.attnum = k.attnum
            SQL;
        if ($semantics) {
            $sql .= <<<'SQL'

                JOIN pg_catalog.pg_am AS am ON am.oid = idx.relam
                LEFT JOIN pg_catalog.pg_collation AS co ON co.oid = i.indcollation[(k.ord - 1)::int]
                LEFT JOIN pg_catalog.pg_namespace AS cn ON cn.oid = co.collnamespace
                LEFT JOIN pg_catalog.pg_collation AS aco ON aco.oid = a.attcollation
                LEFT JOIN pg_catalog.pg_namespace AS acn ON acn.oid = aco.collnamespace
                LEFT JOIN pg_catalog.pg_opclass AS op ON op.oid = i.indclass[(k.ord - 1)::int]
                LEFT JOIN pg_catalog.pg_namespace AS opn ON opn.oid = op.opcnamespace
                SQL;
        }

        return $sql . ' WHERE i.indrelid = pg_catalog.to_regclass(?) ORDER BY idx.relname, k.ord';
    }

    private static function sqlite(bool $semantics): string
    {
        $sql = <<<'SQL'
            SELECT i.name AS index_name, c.seqno + 1 AS member_ordinal, c.name AS column_name,
                   i."unique" AS unique_flag, CASE WHEN i.origin = 'pk' THEN 1 ELSE 0 END AS primary_flag,
                   0 AS included_flag, i.partial AS partial_flag, NULL AS usable_flag,
                   NULL AS prefix_length
            SQL;
        if ($semantics) {
            $sql .= <<<'SQL'
                ,
                   c.coll AS index_collation,
                   NULL AS index_collation_namespace,
                   NULL AS column_collation,
                   NULL AS column_collation_namespace,
                   c.desc AS descending_flag,
                   NULL AS nulls_first_flag,
                   i.origin AS index_origin,
                   'btree' AS index_method,
                   NULL AS operator_class,
                   NULL AS operator_class_namespace,
                   NULL AS default_operator_class_flag,
                   CASE WHEN i."unique" = 1 THEN 0 ELSE NULL END AS nulls_not_distinct_flag,
                   NULL AS visible_flag,
                   NULL AS ignore_duplicate_key_flag,
                   NULL AS immediate_flag,
                   NULL AS exclusion_flag,
                   NULL AS collation_matches_column_flag,
                   NULL AS operator_class_matches_column_type_flag,
                   NULL AS storage_engine,
                   NULL AS unique_checks_flag
                SQL;
        }

        return $sql . <<<'SQL'

            FROM pragma_index_list(?, ?) AS i
            CROSS JOIN pragma_index_xinfo(i.name, ?) AS c
            WHERE c."key" = 1
            ORDER BY i.name, c.seqno
            SQL;
    }

    private static function sqlServer(bool $semantics): string
    {
        $sql = <<<'SQL'
            SELECT i.name AS index_name,
                   CASE WHEN ic.key_ordinal > 0 THEN ic.key_ordinal ELSE ic.index_column_id END AS member_ordinal,
                   c.name AS column_name,
                   CASE WHEN i.is_unique = 1 THEN 1 ELSE 0 END AS unique_flag,
                   CASE WHEN i.is_primary_key = 1 THEN 1 ELSE 0 END AS primary_flag,
                   CASE WHEN ic.is_included_column = 1 THEN 1 ELSE 0 END AS included_flag,
                   CASE WHEN i.has_filter = 1 THEN 1 ELSE 0 END AS partial_flag,
                   CASE WHEN i.is_disabled = 0 AND i.is_hypothetical = 0 THEN 1 ELSE 0 END AS usable_flag,
                   NULL AS prefix_length
            SQL;
        if ($semantics) {
            $sql .= <<<'SQL'
                ,
                   CASE WHEN ic.key_ordinal > 0 AND i.type IN (1, 2) THEN c.collation_name ELSE NULL END AS index_collation,
                   NULL AS index_collation_namespace,
                   c.collation_name AS column_collation,
                   NULL AS column_collation_namespace,
                   CASE WHEN ic.key_ordinal > 0 AND i.type IN (1, 2) THEN CAST(ic.is_descending_key AS int) ELSE NULL END AS descending_flag,
                   NULL AS nulls_first_flag,
                   NULL AS index_origin,
                   i.type_desc AS index_method,
                   NULL AS operator_class,
                   NULL AS operator_class_namespace,
                   NULL AS default_operator_class_flag,
                   CASE WHEN i.is_unique = 1 AND i.type IN (1, 2) THEN 1 ELSE NULL END AS nulls_not_distinct_flag,
                   NULL AS visible_flag,
                   CAST(i.ignore_dup_key AS int) AS ignore_duplicate_key_flag,
                   NULL AS immediate_flag,
                   NULL AS exclusion_flag,
                   CASE WHEN ic.key_ordinal > 0 AND i.type IN (1, 2) AND c.column_id IS NOT NULL THEN 1 ELSE NULL END AS collation_matches_column_flag,
                   NULL AS operator_class_matches_column_type_flag,
                   NULL AS storage_engine,
                   NULL AS unique_checks_flag
                SQL;
        }

        return $sql . <<<'SQL'

            FROM sys.indexes AS i
            JOIN sys.index_columns AS ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id
            LEFT JOIN sys.columns AS c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
            WHERE i.object_id = OBJECT_ID(?, 'U') AND i.index_id > 0
            ORDER BY i.name, ic.is_included_column, member_ordinal, ic.index_column_id
            SQL;
    }
}
