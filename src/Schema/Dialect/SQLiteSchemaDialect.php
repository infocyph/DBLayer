<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema\Dialect;

final class SQLiteSchemaDialect extends SchemaDialect
{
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
        $quote = '"' . str_replace('"', '""', $table) . '"';
        $sql = $namespace === null ? sprintf('PRAGMA table_info(%s)', $quote) : sprintf('PRAGMA "%s".table_info(%s)', str_replace('"', '""', $namespace), $quote);

        return ['sql' => $sql, 'bindings' => [], 'key' => 'name', 'value' => $column];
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

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    #[\Override]
    public function compileDropForeign(string $table, string $name): never
    {
        unset($table, $name);
        $this->unsupported('drop foreign key');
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
        $source = explode('.', $from);
        $target = explode('.', $to);
        $name = array_pop($target);
        array_pop($source);
        if ($target !== [] && $source !== $target) {
            $this->unsupported('rename table across schemas');
        }

        return sprintf('ALTER TABLE %s RENAME TO %s', $this->wrap($from), $this->wrap($name));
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
        $prefix = $namespace === null ? '' : '"' . str_replace('"', '""', $namespace) . '".';

        return ['sql' => 'SELECT 1 FROM ' . $prefix . "sqlite_master WHERE type = 'table' AND name = ? LIMIT 1", 'bindings' => [$table], 'key' => null, 'value' => null];
    }

    #[\Override]
    public function tablesQuery(string $database): array
    {
        unset($database);

        return ['sql' => "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'", 'bindings' => [], 'key' => 'name'];
    }

    /** @throws \Infocyph\DBLayer\Exceptions\SchemaException */
    private function indexInTableSchema(string $table, string $name): string
    {
        $parts = explode('.', $table);
        array_pop($parts);
        if ($parts === []) {
            return $name;
        }
        $index = explode('.', $name);
        if (count($index) === 1) {
            return implode('.', [...$parts, $name]);
        }
        array_pop($index);
        if ($index !== $parts) {
            $this->unsupported('index operation across schemas');
        }

        return $name;
    }
}
