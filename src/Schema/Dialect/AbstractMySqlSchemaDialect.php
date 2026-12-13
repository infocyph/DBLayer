<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema\Dialect;

abstract class AbstractMySqlSchemaDialect extends SchemaDialect
{
    #[\Override]
    public function afterDropAllStatements(): array
    {
        return ['SET FOREIGN_KEY_CHECKS = 1'];
    }

    #[\Override]
    public function beforeDropAllStatements(): array
    {
        return ['SET FOREIGN_KEY_CHECKS = 0'];
    }

    #[\Override]
    public function columnExistsQuery(?string $namespace, string $table, string $column, string $database): array
    {
        unset($database);

        return ['sql' => "SELECT 1 FROM information_schema.columns AS c JOIN information_schema.tables AS t ON t.table_schema = c.table_schema AND t.table_name = c.table_name WHERE c.table_schema = COALESCE(?, DATABASE()) AND c.table_name = ? AND c.column_name = ? AND t.table_type = 'BASE TABLE' LIMIT 1", 'bindings' => [$namespace, $table, $column], 'key' => null, 'value' => null];
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    #[\Override]
    public function compileDropForeign(string $table, string $name): string
    {
        return sprintf('ALTER TABLE %s DROP FOREIGN KEY %s', $this->wrap($table), $this->wrap($name));
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    #[\Override]
    public function compileDropIndex(string $table, string $name): string
    {
        return sprintf('DROP INDEX %s ON %s', $this->wrap($name), $this->wrap($table));
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    #[\Override]
    public function compileDropPrimary(string $table, ?string $name): string
    {
        unset($name);

        return sprintf('ALTER TABLE %s DROP PRIMARY KEY', $this->wrap($table));
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    #[\Override]
    public function compileRenameIndex(string $table, string $from, string $to): string
    {
        return sprintf('ALTER TABLE %s RENAME INDEX %s TO %s', $this->wrap($table), $this->wrap($from), $this->wrap($to));
    }

    #[\Override]
    public function isMySqlFamily(): bool
    {
        return true;
    }

    #[\Override]
    public function maxIdentifierLength(): ?int
    {
        return 64;
    }

    #[\Override]
    public function supportsTransactionalDdl(): bool
    {
        return false;
    }

    #[\Override]
    public function tableExistsQuery(?string $namespace, string $table, string $database): array
    {
        unset($database);

        return ['sql' => "SELECT 1 FROM information_schema.tables WHERE table_schema = COALESCE(?, DATABASE()) AND table_name = ? AND table_type = 'BASE TABLE' LIMIT 1", 'bindings' => [$namespace, $table], 'key' => null, 'value' => null];
    }

    #[\Override]
    public function tablesQuery(string $database): array
    {
        return ['sql' => 'SELECT table_name FROM information_schema.tables WHERE table_schema = ? AND table_type = ?', 'bindings' => [$database, 'BASE TABLE'], 'key' => 'table_name'];
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    #[\Override]
    public function wrap(string $identifier): string
    {
        return implode('.', array_map(static fn(string $part): string => '`' . $part . '`', $this->validatedIdentifierParts($identifier)));
    }
}
