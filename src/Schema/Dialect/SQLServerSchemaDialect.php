<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema\Dialect;

use Infocyph\DBLayer\Exceptions\SchemaException;

final class SQLServerSchemaDialect extends SchemaDialect
{
    #[\Override]
    public function beforeDropAllStatements(): array
    {
        return ["DECLARE @dblayer_sql nvarchar(max) = N''; SELECT @dblayer_sql += N'ALTER TABLE ' + QUOTENAME(SCHEMA_NAME(t.schema_id)) + N'.' + QUOTENAME(t.name) + N' DROP CONSTRAINT ' + QUOTENAME(fk.name) + N';' FROM sys.foreign_keys fk JOIN sys.tables t ON t.object_id = fk.parent_object_id WHERE t.is_ms_shipped = 0; IF @dblayer_sql <> N'' EXEC sp_executesql @dblayer_sql"];
    }

    #[\Override]
    public function columnExistsQuery(?string $namespace, string $table, string $column, string $database): array
    {
        unset($database);

        return ['sql' => "SELECT TOP (1) 1 FROM sys.tables AS t JOIN sys.columns AS c ON c.object_id = t.object_id WHERE t.object_id = OBJECT_ID(COALESCE(QUOTENAME(?) + '.', '') + QUOTENAME(?), 'U') AND c.name = ?", 'bindings' => [$namespace, $table, $column], 'key' => null, 'value' => null];
    }

    /** @throws SchemaException */
    #[\Override]
    public function compileAddCheck(string $table, string $definition): string
    {
        return sprintf('ALTER TABLE %s WITH CHECK ADD %s', $this->wrap($table), $definition);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    #[\Override]
    public function compileAddColumn(string $table, string $definition): string
    {
        return sprintf('ALTER TABLE %s ADD %s', $this->wrap($table), $definition);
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
        $name ??= $this->defaultPrimaryName($table);

        return sprintf('ALTER TABLE %s DROP CONSTRAINT %s', $this->wrap($table), $this->wrap($name));
    }

    /** @throws SchemaException */
    #[\Override]
    public function compileRenameColumn(string $table, string $from, string $to): string
    {
        $table = implode('.', $this->validatedIdentifierParts($table));
        $from = $this->validatedRenameLeaf($from);
        $to = $this->validatedRenameLeaf($to);

        return sprintf("EXEC sp_rename N'%s', N'%s', N'COLUMN'", $table . '.' . $from, $to);
    }

    /** @throws SchemaException */
    #[\Override]
    public function compileRenameIndex(string $table, string $from, string $to): string
    {
        $table = implode('.', $this->validatedIdentifierParts($table));
        $from = $this->validatedRenameLeaf($from);
        $to = $this->validatedRenameLeaf($to);

        return sprintf("EXEC sp_rename N'%s', N'%s', N'INDEX'", $table . '.' . $from, $to);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    #[\Override]
    public function compileRenameTable(string $from, string $to): string
    {
        $fromParts = $this->validatedIdentifierParts($from);
        $toParts = $this->validatedIdentifierParts($to);
        $fromSchema = count($fromParts) > 1 ? implode('.', array_slice($fromParts, 0, -1)) : null;
        $toSchema = count($toParts) > 1 ? implode('.', array_slice($toParts, 0, -1)) : null;
        if ($toSchema !== null && $fromSchema !== $toSchema) {
            throw SchemaException::unsupported('mssql', 'rename table across schemas');
        }

        return sprintf("EXEC sp_rename N'%s', N'%s'", implode('.', $fromParts), $toParts[count($toParts) - 1]);
    }

    #[\Override]
    public function defaultPrimaryName(string $table): string
    {
        $name = strtolower(str_replace('.', '_', $table) . '_primary');
        $max = $this->maxIdentifierLength();
        if (strlen($name) <= $max) {
            return $name;
        }
        $hash = '_' . substr(hash('xxh3', $name), 0, 8);

        return substr($name, 0, $max - strlen($hash)) . $hash;
    }

    #[\Override]
    public function isSqlServer(): bool
    {
        return true;
    }

    #[\Override]
    public function maxIdentifierLength(): int
    {
        return 128;
    }

    #[\Override]
    public function name(): string
    {
        return 'mssql';
    }

    #[\Override]
    public function normalizeForeignAction(string $action): string
    {
        return $action === 'RESTRICT' ? 'NO ACTION' : $action;
    }

    #[\Override]
    public function tableExistsQuery(?string $namespace, string $table, string $database): array
    {
        unset($database);

        return ['sql' => "SELECT TOP (1) 1 FROM sys.tables WHERE object_id = OBJECT_ID(COALESCE(QUOTENAME(?) + '.', '') + QUOTENAME(?), 'U')", 'bindings' => [$namespace, $table], 'key' => null, 'value' => null];
    }

    #[\Override]
    public function tablesQuery(string $database): array
    {
        return ['sql' => "SELECT table_schema + '.' + table_name AS qualified_name FROM information_schema.tables WHERE table_catalog = ? AND table_type = 'BASE TABLE' AND table_schema NOT IN ('sys', 'INFORMATION_SCHEMA')", 'bindings' => [$database], 'key' => 'qualified_name'];
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    #[\Override]
    public function wrap(string $identifier): string
    {
        return implode('.', array_map(static fn(string $part): string => '[' . $part . ']', $this->validatedIdentifierParts($identifier)));
    }

    /** @throws SchemaException */
    private function validatedRenameLeaf(string $identifier): string
    {
        $parts = $this->validatedIdentifierParts($identifier);
        if (count($parts) !== 1) {
            throw SchemaException::invalid('Rename column and index names must be unqualified.');
        }

        return $parts[0];
    }
}
