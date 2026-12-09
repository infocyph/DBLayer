<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Driver\SQLServer;

use Infocyph\DBLayer\Driver\AbstractSqlCompiler;
use Infocyph\DBLayer\Query\Core\QueryPayload;
use LogicException;

/**
 * Microsoft SQL Server (T-SQL) compiler.
 */
final class SQLServerCompiler extends AbstractSqlCompiler
{
    /**
     * Compile conditional INSERT without an UPDATE or broad duplicate handler.
     * The caller must validate the conflict index and schema before execution.
     * @param list<string> $uniqueBy
     * @throws LogicException
     */
    #[\Override]
    protected function compileClaim(string $insertSql, array $uniqueBy): string
    {
        [$table, $columnSql, $valuesSql, $columns] = $this->splitInsert($insertSql);
        if ($uniqueBy === []) {
            // A targetless strict INSERT must establish a safe native session
            // and transaction contract at execution, before reaching the server.
            return 'INSERT INTO ' . $table . ' (' . $columnSql . ') OUTPUT 1 VALUES ' . $valuesSql;
        }
        $sourceValues = implode(', ', array_map(
            static fn(string $column): string => 'source.' . $column,
            $columns,
        ));
        $predicate = implode(' AND ', array_map(
            function (string $column): string {
                $wrapped = $this->wrapIdentifier($column);

                return 'target.' . $wrapped . ' = source.' . $wrapped;
            },
            $uniqueBy,
        ));

        return 'INSERT INTO ' . $table . ' (' . $columnSql . ') OUTPUT INSERTED.'
            . $this->wrapIdentifier($uniqueBy[0]) . ' SELECT ' . $sourceValues
            . ' FROM (VALUES ' . $valuesSql . ') AS source (' . $columnSql . ')'
            . ' WHERE NOT EXISTS (SELECT 1 FROM ' . $table
            . ' AS target WITH (UPDLOCK, HOLDLOCK) WHERE ' . $predicate . ')';
    }

    #[\Override]
    protected function compileCtePrefix(bool $recursive): string
    {
        return $recursive ? 'WITH' : parent::compileCtePrefix(false);
    }

    /**
     * @throws \LogicException
     */
    #[\Override]
    protected function compileFrom(QueryPayload $payload): string
    {
        $from = parent::compileFrom($payload);

        if ($payload->lock === null || $from === '') {
            return $from;
        }

        if ($payload->sourceQuery !== null) {
            throw new LogicException('SQL Server lock hints are not supported on derived FROM sources.');
        }

        $hints = match ($payload->lock) {
            'update' => 'UPDLOCK, ROWLOCK',
            'shared' => 'HOLDLOCK, ROWLOCK',
            default => throw new LogicException("Unsupported SQL Server lock mode [{$payload->lock}]."),
        };

        return $from . ' WITH (' . $hints . ')';
    }

    /**
     * @throws \LogicException
     */
    #[\Override]
    protected function compileLimitOffset(QueryPayload $payload): string
    {
        if ($payload->offset === null) {
            return '';
        }

        if ($payload->orders === []) {
            throw new LogicException('SQL Server OFFSET requires an explicit deterministic ORDER BY clause.');
        }

        $sql = 'OFFSET ' . $payload->offset . ' ROWS';

        if ($payload->limit !== null) {
            $sql .= ' FETCH NEXT ' . $payload->limit . ' ROWS ONLY';
        }

        return $sql;
    }

    #[\Override]
    protected function compileLock(string $lock): string
    {
        return match ($lock) {
            'update', 'shared' => '',
            default => throw new LogicException("Unsupported SQL Server lock mode [{$lock}]."),
        };
    }

    /**
     * @param list<string> $returning
     * @throws \LogicException
     */
    #[\Override]
    protected function compileReturning(string $sql, array $returning): string
    {
        $projection = implode(', ', array_map(
            fn(string $column): string => $column === '*'
                ? 'INSERTED.*'
                : 'INSERTED.' . $this->wrapIdentifier($column),
            $returning,
        ));

        if (str_starts_with($sql, 'MERGE ')) {
            return rtrim($sql, ';') . ' OUTPUT ' . $projection . ';';
        }

        $rewritten = preg_replace(
            '/\sVALUES\s/i',
            ' OUTPUT ' . $projection . ' VALUES ',
            $sql,
            1,
        );

        if (!is_string($rewritten) || $rewritten === $sql) {
            throw new LogicException('Unable to place SQL Server OUTPUT clause in INSERT statement.');
        }

        return $rewritten;
    }

    #[\Override]
    protected function compileSelectList(QueryPayload $payload): string
    {
        $select = parent::compileSelectList($payload);

        if ($payload->limit === null || $payload->offset !== null) {
            return $select;
        }

        return preg_replace(
            '/\ASELECT\s+(DISTINCT\s+)?/i',
            'SELECT $1TOP (' . $payload->limit . ') ',
            $select,
            1,
        ) ?? $select;
    }

    /**
     * @param list<string> $uniqueBy
     * @param list<string> $update
     * @throws \LogicException
     */
    #[\Override]
    protected function compileUpsert(string $insertSql, array $uniqueBy, array $update): string
    {
        if ($uniqueBy === []) {
            throw new LogicException('SQL Server UPSERT requires at least one unique key column.');
        }

        [$table, $columnSql, $valuesSql, $columns] = $this->splitInsert($insertSql);

        $sourceValues = implode(', ', array_map(
            static fn(string $column): string => 'source.' . $column,
            $columns,
        ));
        $on = implode(' AND ', array_map(
            fn(string $column): string => 'target.' . $this->wrapIdentifier($column)
                . ' = source.' . $this->wrapIdentifier($column),
            $uniqueBy,
        ));

        $sql = 'MERGE INTO ' . $table . ' WITH (HOLDLOCK) AS target '
            . 'USING (VALUES ' . $valuesSql . ') AS source (' . $columnSql . ') '
            . 'ON ' . $on . ' ';

        if ($update !== []) {
            $assignments = implode(', ', array_map(
                fn(string $column): string => 'target.' . $this->wrapIdentifier($column)
                    . ' = source.' . $this->wrapIdentifier($column),
                $update,
            ));
            $sql .= 'WHEN MATCHED THEN UPDATE SET ' . $assignments . ' ';
        }

        return $sql
            . 'WHEN NOT MATCHED THEN INSERT (' . $columnSql . ') VALUES (' . $sourceValues . ');';
    }

    #[\Override]
    protected function truncateStatementForTable(string $wrappedTable): string
    {
        return 'DELETE FROM ' . $wrappedTable;
    }

    #[\Override]
    protected function wrapIdentifier(string $identifier): string
    {
        $identifier = trim($identifier);

        if ($identifier === '' || $identifier === '*') {
            return $identifier;
        }

        if (str_contains($identifier, '(') || str_contains($identifier, ' ')) {
            return $identifier;
        }

        return implode('.', array_map(
            static fn(string $part): string => $part === '*' ? '*' : '[' . str_replace(']', ']]', $part) . ']',
            explode('.', $identifier),
        ));
    }

    /**
     * @return array{string,string,string,list<string>}
     * @throws LogicException
     */
    private function splitInsert(string $insertSql): array
    {
        if (preg_match('/\AINSERT INTO (.+?) \((.+)\) VALUES (.+)\z/s', $insertSql, $matches) !== 1) {
            throw new LogicException('Unable to compile SQL Server conditional mutation from INSERT payload.');
        }

        $table = $matches[1];
        $columnSql = $matches[2];
        $valuesSql = $matches[3];
        $columns = array_map(trim(...), explode(',', $columnSql));

        return [$table, $columnSql, $valuesSql, $columns];
    }
}
