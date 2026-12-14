<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema\Dialect;

final class SQLiteSchemaDialect extends SchemaDialect
{
    /** Resolve one object using SQLite's temp, main, attached search order. */
    public const string RESOLVED_OBJECT_SQL = <<<'SQL'
        SELECT t.schema, t.name, t.type, t.wr
        FROM pragma_table_list AS t
        JOIN pragma_database_list AS db ON db.name = t.schema
        WHERE t.name = ? COLLATE NOCASE AND t.schema = COALESCE(?, t.schema) COLLATE NOCASE
        ORDER BY CASE t.schema WHEN 'temp' THEN 0 WHEN 'main' THEN 1 ELSE 2 END, db.seq
        LIMIT 1
        SQL;

    #[\Override]
    public function afterDropAllStatements(): array
    {
        return ['PRAGMA foreign_keys = ON'];
    }

    #[\Override]
    public function beforeDropAllStatements(): array
    {
        return ['PRAGMA foreign_keys = OFF'];
    }

    #[\Override]
    public function columnExistsQuery(?string $namespace, string $table, string $column, string $database): array
    {
        unset($database);
        $sql = 'SELECT 1 FROM (' . self::RESOLVED_OBJECT_SQL . ") AS t CROSS JOIN pragma_table_xinfo(t.name, t.schema) AS c WHERE t.type IN ('table', 'virtual', 'shadow') AND c.name = ? COLLATE NOCASE";

        return ['sql' => $sql, 'bindings' => [$table, $namespace, $column], 'key' => null, 'value' => null];
    }

    /**
     * @param list<string> $columns
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    #[\Override]
    public function compileCreateIndex(string $table, string $name, array $columns, bool $unique): string
    {
        $parts = explode('.', $table);
        $leaf = array_pop($parts);
        if (count($parts) > 1) {
            $this->unsupported('index operation with multiple namespace segments');
        }

        return parent::compileCreateIndex($leaf, $this->indexInTableSchema($table, $name), $columns, $unique);
    }

    /** @throws \Infocyph\DBLayer\Exceptions\SchemaException */
    #[\Override]
    public function compileDropIndex(string $table, string $name): string
    {
        return 'DROP INDEX ' . $this->wrap($this->indexInTableSchema($table, $name));
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    #[\Override]
    public function compileDropPrimary(string $table, ?string $name): never
    {
        unset($table, $name);
        $this->unsupported('drop primary key');
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    #[\Override]
    public function compileRenameIndex(string $table, string $from, string $to): never
    {
        unset($table, $from, $to);
        $this->unsupported('rename index');
    }

    /** @throws \Infocyph\DBLayer\Exceptions\SchemaException */
    #[\Override]
    public function compileRenameTable(string $from, string $to): string
    {
        return $this->compileLocalRenameTable($from, $to);
    }

    #[\Override]
    public function isSqlite(): bool
    {
        return true;
    }

    #[\Override]
    public function name(): string
    {
        return 'sqlite';
    }

    #[\Override]
    public function supportsAddPrimaryKey(): bool
    {
        return false;
    }

    #[\Override]
    public function supportsAlterForeignKeys(): bool
    {
        return false;
    }

    #[\Override]
    public function tableExistsQuery(?string $namespace, string $table, string $database): array
    {
        unset($database);

        return ['sql' => 'SELECT 1 FROM (' . self::RESOLVED_OBJECT_SQL . ") AS resolved WHERE type IN ('table', 'virtual', 'shadow')", 'bindings' => [$table, $namespace], 'key' => null, 'value' => null];
    }

    #[\Override]
    public function tablesQuery(string $database): array
    {
        unset($database);

        return ['sql' => "SELECT name FROM main.sqlite_schema WHERE type = 'table' AND substr(lower(name), 1, 7) <> 'sqlite_'", 'bindings' => [], 'key' => 'name'];
    }
}
