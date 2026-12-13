<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema\Dialect;

use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Blueprint;

abstract class SchemaDialect
{
    /** @return array{sql:string,bindings:list<mixed>,key:?string,value:mixed} */
    abstract public function columnExistsQuery(?string $namespace, string $table, string $column, string $database): array;

    abstract public function name(): string;

    /** @return array{sql:string,bindings:list<mixed>,key:?string,value:mixed} */
    abstract public function tableExistsQuery(?string $namespace, string $table, string $database): array;

    /** @return array{sql:string,bindings:list<mixed>,key:string} */
    abstract public function tablesQuery(string $database): array;

    /** @return list<string> */
    public function afterDropAllStatements(): array
    {
        return [];
    }

    /** @return list<string> */
    public function beforeDropAllStatements(): array
    {
        return [];
    }

    /** @throws SchemaException */
    public function compileAddCheck(string $table, string $definition): string
    {
        return sprintf('ALTER TABLE %s ADD %s', $this->wrap($table), $definition);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function compileAddColumn(string $table, string $definition): string
    {
        return sprintf('ALTER TABLE %s ADD COLUMN %s', $this->wrap($table), $definition);
    }

    /** @throws SchemaException */
    public function compileAlterNullability(string $table, string $column, bool $nullable): string
    {
        if (!$this->isPostgreSql() && !$this->isSqlite()) {
            $this->unsupported('alter nullability without a complete column definition');
        }
        Blueprint::assertUnqualifiedIdentifier($column);

        return sprintf('ALTER TABLE %s ALTER COLUMN %s %s NOT NULL', $this->wrap($table), $this->wrap($column), $nullable ? 'DROP' : 'SET');
    }

    /**
     * @param list<string> $columns
     * @throws SchemaException
     */
    public function compileCreateIndex(string $table, string $name, array $columns, bool $unique): string
    {
        return sprintf('CREATE %sINDEX %s ON %s (%s)', $unique ? 'UNIQUE ' : '', $this->wrap($name), $this->wrap($table), implode(', ', array_map($this->wrap(...), $columns)));
    }

    /** @throws SchemaException */
    public function compileDropCheck(string $table, string $name): string
    {
        return sprintf('ALTER TABLE %s DROP CONSTRAINT %s', $this->wrap($table), $this->wrap($name));
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function compileDropForeign(string $table, string $name): string
    {
        return sprintf('ALTER TABLE %s DROP CONSTRAINT %s', $this->wrap($table), $this->wrap($name));
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function compileDropIndex(string $table, string $name): string
    {
        unset($table);

        return 'DROP INDEX ' . $this->wrap($name);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function compileDropPrimary(string $table, ?string $name): string
    {
        $name ??= str_replace('.', '_', $table) . '_pkey';

        return sprintf('ALTER TABLE %s DROP CONSTRAINT %s', $this->wrap($table), $this->wrap($name));
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function compileRenameColumn(string $table, string $from, string $to): string
    {
        return sprintf('ALTER TABLE %s RENAME COLUMN %s TO %s', $this->wrap($table), $this->wrap($from), $this->wrap($to));
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function compileRenameIndex(string $table, string $from, string $to): string
    {
        unset($table);

        return sprintf('ALTER INDEX %s RENAME TO %s', $this->wrap($from), $this->wrap($to));
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function compileRenameTable(string $from, string $to): string
    {
        return sprintf('ALTER TABLE %s RENAME TO %s', $this->wrap($from), $this->wrap($to));
    }

    public function defaultPrimaryName(string $table): ?string
    {
        unset($table);

        return null;
    }

    public function dropTableSuffix(): string
    {
        return '';
    }

    public function isMySqlFamily(): bool
    {
        return false;
    }

    public function isPostgreSql(): bool
    {
        return false;
    }

    public function isSqlite(): bool
    {
        return false;
    }

    public function isSqlServer(): bool
    {
        return false;
    }

    public function maxIdentifierLength(): ?int
    {
        return null;
    }

    public function normalizeForeignAction(string $action): string
    {
        return $action;
    }

    public function supportsAddPrimaryKey(): bool
    {
        return true;
    }

    public function supportsAlterForeignKeys(): bool
    {
        return true;
    }

    public function supportsTransactionalDdl(): bool
    {
        return true;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function wrap(string $identifier): string
    {
        return implode('.', array_map(static fn(string $part): string => '"' . $part . '"', $this->validatedIdentifierParts($identifier)));
    }

    /** @throws SchemaException */
    protected function compileLocalRenameTable(string $from, string $to): string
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

    /** @throws \Infocyph\DBLayer\Exceptions\SchemaException */
    protected function indexInTableSchema(string $table, string $name): string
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

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    protected function unsupported(string $operation): never
    {
        throw SchemaException::unsupported($this->name(), $operation);
    }

    /**
     * @return non-empty-list<string>
     * @throws SchemaException
     */
    protected function validatedIdentifierParts(string $identifier): array
    {
        $parts = explode('.', Blueprint::validatedIdentifier($identifier));
        $maxLength = $this->maxIdentifierLength();
        if ($maxLength !== null) {
            foreach ($parts as $part) {
                if (strlen($part) > $maxLength) {
                    throw SchemaException::invalid(sprintf('Schema identifier "%s" exceeds the %d-byte limit for %s.', $part, $maxLength, $this->name()));
                }
            }
        }

        return $parts;
    }
}
