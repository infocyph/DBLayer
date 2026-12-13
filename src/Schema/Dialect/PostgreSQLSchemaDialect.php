<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema\Dialect;

final class PostgreSQLSchemaDialect extends SchemaDialect
{
    #[\Override]
    public function columnExistsQuery(?string $namespace, string $table, string $column, string $database): array
    {
        unset($database);

        return ['sql' => 'SELECT 1 FROM information_schema.columns WHERE table_schema = COALESCE(?, current_schema()) AND table_name = ? AND column_name = ? LIMIT 1', 'bindings' => [$namespace, $table, $column], 'key' => null, 'value' => null];
    }

    /** @throws \Infocyph\DBLayer\Exceptions\SchemaException */
    #[\Override]
    public function compileDropIndex(string $table, string $name): string
    {
        return 'DROP INDEX ' . $this->wrap($this->indexInTableSchema($table, $name));
    }

    /** @throws \Infocyph\DBLayer\Exceptions\SchemaException */
    #[\Override]
    public function compileRenameIndex(string $table, string $from, string $to): string
    {
        if (str_contains($to, '.')) {
            $this->unsupported('rename index to a qualified name');
        }

        return sprintf('ALTER INDEX %s RENAME TO %s', $this->wrap($this->indexInTableSchema($table, $from)), $this->wrap($to));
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
    public function dropTableSuffix(): string
    {
        return ' CASCADE';
    }

    #[\Override]
    public function isPostgreSql(): bool
    {
        return true;
    }

    #[\Override]
    public function maxIdentifierLength(): int
    {
        return 63;
    }

    #[\Override]
    public function name(): string
    {
        return 'pgsql';
    }

    #[\Override]
    public function tableExistsQuery(?string $namespace, string $table, string $database): array
    {
        unset($database);

        return ['sql' => 'SELECT 1 FROM information_schema.tables WHERE table_schema = COALESCE(?, current_schema()) AND table_name = ? LIMIT 1', 'bindings' => [$namespace, $table], 'key' => null, 'value' => null];
    }

    #[\Override]
    public function tablesQuery(string $database): array
    {
        unset($database);

        return ['sql' => 'SELECT tablename FROM pg_catalog.pg_tables WHERE schemaname = current_schema()', 'bindings' => [], 'key' => 'tablename'];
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
