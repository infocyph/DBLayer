<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Driver\Support\TablePrefixMapper;
use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Dialect\SchemaDialect;
use Infocyph\DBLayer\Schema\Dialect\SchemaDialectRegistry;

final readonly class SchemaGrammar
{
    private const array FOREIGN_ACTIONS = ['CASCADE', 'NO ACTION', 'RESTRICT', 'SET DEFAULT', 'SET NULL'];

    private SchemaColumnCompiler $columnCompiler;

    private SchemaDialect $dialect;

    public function __construct(string $driver, private string $tablePrefix = '')
    {
        $this->dialect = SchemaDialectRegistry::resolve($driver);
        $this->columnCompiler = new SchemaColumnCompiler($this->dialect);
    }

    /** @return list<string> */
    public function afterDropAllStatements(): array
    {
        return $this->dialect->afterDropAllStatements();
    }

    /** @return list<string> */
    public function beforeDropAllStatements(): array
    {
        return $this->dialect->beforeDropAllStatements();
    }

    /** @return array{sql:string,bindings:list<mixed>,key:?string,value:mixed} */
    public function columnExistsQuery(?string $namespace, string $table, string $column, string $database): array
    {
        return $this->dialect->columnExistsQuery($namespace, $table, $column, $database);
    }

    /**
     * @return non-empty-list<string>
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function compile(Blueprint $blueprint): array
    {
        $this->validateObjectNames($blueprint);

        return $blueprint->creating ? $this->compileCreate($blueprint) : $this->compileAlter($blueprint);
    }

    /**
     * @param list<string> $tables
     * @return list<string>
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function compileBulkDrop(array $tables): array
    {
        if ($tables === []) {
            return [];
        }
        if ($this->dialect->isPostgreSql()) {
            return ['DROP TABLE IF EXISTS ' . implode(', ', array_map($this->wrapTable(...), $tables)) . ' RESTRICT'];
        }

        return array_map(fn(string $table): string => $this->compileDrop($table, true), $tables);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function compileDrop(string $table, bool $ifExists = false): string
    {
        Blueprint::assertIdentifier($table);

        return sprintf('DROP TABLE %s%s', $ifExists ? 'IF EXISTS ' : '', $this->wrapTable($table));
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function compileRename(string $from, string $to): string
    {
        Blueprint::assertIdentifier($from);
        Blueprint::assertIdentifier($to);

        return $this->dialect->compileRenameTable($this->physicalTable($from), $this->physicalTable($to));
    }

    public function driver(): string
    {
        return $this->dialect->name();
    }

    public function dropTableSuffix(): string
    {
        return $this->dialect->dropTableSuffix();
    }

    /**
     * Derive explicit and implicit network CHECK expectations from the CREATE declaration.
     *
     * @return list<array{name:?string,expression:string}>
     * @throws SchemaException
     */
    public function networkCheckExpectations(Blueprint $blueprint): array
    {
        if ($this->dialect->isSqlite() || !$blueprint->creating) {
            throw SchemaException::unsupported($this->driver(), 'network CREATE CHECK expectations');
        }
        $this->compile($blueprint);
        $checks = [];
        foreach ($blueprint->columns() as $column) {
            foreach ($this->columnCompiler->checkExpressions($column) as $expression) {
                $checks[] = ['name' => null, 'expression' => $expression];
            }
            if ($this->driver() === 'mariadb' && in_array($column->type, ['json', 'jsonb'], true)) {
                $checks[] = ['name' => null, 'expression' => 'json_valid(' . $this->wrap($column->name) . ')'];
            }
        }
        foreach ($blueprint->checks() as $name => $predicate) {
            $checks[] = ['name' => $name, 'expression' => $predicate->compile($this->dialect)];
        }

        return $checks;
    }

    /**
     * Derive the exact SQLite CHECK inventory from the real CREATE compiler.
     * Includes unnamed column checks emitted by the compiler.
     *
     * @return list<array{name:?string,expression:string}>
     * @throws SchemaException
     */
    public function sqliteCheckExpectations(Blueprint $blueprint): array
    {
        if (!$this->dialect->isSqlite() || !$blueprint->creating) {
            throw SchemaException::unsupported($this->driver(), 'SQLite CREATE CHECK expectations');
        }
        $statements = $this->compile($blueprint);

        return SQLiteTableDefinitionScanner::checks($statements[0]);
    }

    public function supportsTransactionalDdl(): bool
    {
        return $this->dialect->supportsTransactionalDdl();
    }

    /** @return array{sql:string,bindings:list<mixed>,key:?string,value:mixed} */
    public function tableExistsQuery(?string $namespace, string $table, string $database): array
    {
        return $this->dialect->tableExistsQuery($namespace, $table, $database);
    }

    /** @return array{sql:string,bindings:list<mixed>,key:string} */
    public function tablesQuery(string $database): array
    {
        return $this->dialect->tablesQuery($database);
    }

    /**
     * @return non-empty-list<string>
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function compileAlter(Blueprint $blueprint): array
    {
        $statements = $this->compileAlterColumns($blueprint);
        foreach ($this->effectiveIndexes($blueprint) as $index) {
            if ($index['type'] === 'primary') {
                if (!$this->dialect->supportsAddPrimaryKey()) {
                    throw SchemaException::unsupported($this->driver(), 'add primary key');
                }
                $statements[] = sprintf('ALTER TABLE %s ADD %s', $this->wrapTable($blueprint->table), $this->compilePrimaryConstraint($index['columns'], $index['name'], $blueprint->table));

                continue;
            }
            $statements[] = $this->compileCreateIndex($blueprint->table, $index['columns'], $index['type'] === 'unique', $index['name']);
        }
        foreach ($blueprint->foreignKeys() as $foreign) {
            if (!$this->dialect->supportsAlterForeignKeys()) {
                throw SchemaException::unsupported($this->driver(), 'add foreign key to existing table');
            }
            $statements[] = sprintf('ALTER TABLE %s ADD %s', $this->wrapTable($blueprint->table), $this->compileForeignConstraint($blueprint->table, $foreign));
        }
        foreach ($blueprint->checks() as $name => $predicate) {
            $statements[] = $this->dialect->compileAddCheck($this->physicalTable($blueprint->table), $this->compileCheckConstraint($name, $predicate));
        }
        foreach ($blueprint->commands() as $command) {
            $statements[] = $this->compileCommand($blueprint->table, $command);
        }
        if ($statements === []) {
            throw SchemaException::invalid(sprintf('No schema changes were defined for table "%s".', $blueprint->table));
        }

        return $statements;
    }

    /**
     * @return list<string>
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function compileAlterColumns(Blueprint $blueprint): array
    {
        $statements = [];
        $table = $this->wrapTable($blueprint->table);
        foreach ($blueprint->columns() as $column) {
            if ($column->change) {
                array_push($statements, ...$this->columnCompiler->compileChange($table, $column));

                continue;
            }
            $statements[] = $this->dialect->compileAddColumn($this->physicalTable($blueprint->table), $this->columnCompiler->compile($column));
        }

        return $statements;
    }

    /** @throws SchemaException */
    private function compileCheckConstraint(string $name, CheckPredicate $predicate): string
    {
        return sprintf('CONSTRAINT %s CHECK (%s)', $this->wrap($name), $predicate->compile($this->dialect));
    }

    /**
     * @param array{type:string,from?:string,to?:string,name?:string} $command
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function compileCommand(string $table, array $command): string
    {
        $physical = $this->physicalTable($table);
        $wrappedTable = $this->wrap($physical);

        return match ($command['type']) {
            'dropNotNull', 'setNotNull' => $this->dialect->compileAlterNullability($physical, $command['name'] ?? '', $command['type'] === 'dropNotNull'),
            'dropCheck' => $this->dialect->compileDropCheck($physical, $command['name'] ?? ''),
            'dropColumn' => sprintf('ALTER TABLE %s DROP COLUMN %s', $wrappedTable, $this->wrap($command['name'] ?? '')),
            'renameColumn' => $this->dialect->compileRenameColumn($physical, $command['from'] ?? '', $command['to'] ?? ''),
            'dropIndex', 'dropUnique' => $this->dialect->compileDropIndex($physical, $command['name'] ?? ''),
            'dropPrimary' => $this->dialect->compileDropPrimary($physical, $command['name'] ?? null),
            'dropForeign' => $this->dialect->compileDropForeign($physical, $command['name'] ?? ''),
            'renameIndex' => $this->dialect->compileRenameIndex($physical, $command['from'] ?? '', $command['to'] ?? ''),
            default => throw SchemaException::invalid(sprintf('Unknown schema command "%s".', $command['type'])),
        };
    }

    /**
     * @return non-empty-list<string>
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function compileCreate(Blueprint $blueprint): array
    {
        $this->validateCreateDefinition($blueprint);
        $definitions = array_map($this->columnCompiler->compile(...), $blueprint->columns());
        $primaryCount = count(array_filter($blueprint->columns(), static fn(ColumnDefinition $column): bool => $column->primary))
            + count(array_filter($blueprint->indexes(), static fn(array $index): bool => $index['type'] === 'primary'));
        if ($primaryCount > 1) {
            throw SchemaException::invalid('A table may define only one primary-key constraint.');
        }
        $primaryColumns = array_values(array_map(static fn(ColumnDefinition $column): string => $column->name, array_filter($blueprint->columns(), static fn(ColumnDefinition $column): bool => $column->primary)));
        if ($primaryColumns !== [] && $this->dialect->defaultPrimaryName($this->physicalTable($blueprint->table)) !== null) {
            $definitions[] = $this->compilePrimaryConstraint($primaryColumns, null, $blueprint->table);
        }
        foreach ($blueprint->indexes() as $index) {
            if ($index['type'] === 'primary') {
                $definitions[] = $this->compilePrimaryConstraint($index['columns'], $index['name'], $blueprint->table);
            }
        }
        foreach ($blueprint->foreignKeys() as $foreign) {
            $definitions[] = $this->compileForeignConstraint($blueprint->table, $foreign);
        }
        foreach ($blueprint->checks() as $name => $predicate) {
            $definitions[] = $this->compileCheckConstraint($name, $predicate);
        }
        $statements = [sprintf('CREATE TABLE %s (%s)', $this->wrapTable($blueprint->table), implode(', ', $definitions))];
        foreach ($this->effectiveIndexes($blueprint) as $index) {
            if ($index['type'] !== 'primary') {
                $statements[] = $this->compileCreateIndex($blueprint->table, $index['columns'], $index['type'] === 'unique', $index['name']);
            }
        }

        return $statements;
    }

    /**
     * @param list<string> $columns
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function compileCreateIndex(string $table, array $columns, bool $unique, ?string $name): string
    {
        $this->validateKeyColumns($columns);
        $resolvedName = $name ?? $this->defaultIndexName($table, $columns, $unique ? 'unique' : 'index');

        return $this->dialect->compileCreateIndex($this->physicalTable($table), $resolvedName, $columns, $unique);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function compileForeignConstraint(string $table, ForeignKeyDefinition $foreign): string
    {
        if ($foreign->referencedTable === '') {
            throw SchemaException::invalid('A foreign key must define its referenced table with on().');
        }
        Blueprint::assertIdentifier($foreign->referencedTable);
        $this->validateKeyColumns($foreign->columns);
        $this->validateKeyColumns($foreign->referencedColumns);
        if (count($foreign->columns) !== count($foreign->referencedColumns)) {
            throw SchemaException::invalid('Foreign key column counts must match.');
        }
        $name = $foreign->name ?? $this->defaultIndexName($table, $foreign->columns, 'foreign');
        Blueprint::assertUnqualifiedIdentifier($name);
        $sql = sprintf('CONSTRAINT %s FOREIGN KEY (%s) REFERENCES %s (%s)', $this->wrap($name), $this->wrapList($foreign->columns), $this->wrapTable($foreign->referencedTable), $this->wrapList($foreign->referencedColumns));
        if ($foreign->onDelete !== null) {
            $sql .= ' ON DELETE ' . $this->foreignAction($foreign->onDelete);
        }
        if ($foreign->onUpdate !== null) {
            $sql .= ' ON UPDATE ' . $this->foreignAction($foreign->onUpdate);
        }

        return $sql;
    }

    /**
     * @param list<string> $columns
     * @throws SchemaException
     */
    private function compilePrimaryConstraint(array $columns, ?string $name, ?string $table = null): string
    {
        $this->validateKeyColumns($columns);
        if ($name === null && $table !== null) {
            $name = $this->dialect->defaultPrimaryName($this->physicalTable($table));
        }
        if ($name !== null) {
            Blueprint::assertUnqualifiedIdentifier($name);
        }
        $prefix = $name === null ? '' : 'CONSTRAINT ' . $this->wrap($name) . ' ';

        return sprintf('%sPRIMARY KEY (%s)', $prefix, $this->wrapList($columns));
    }

    /** @param list<string> $columns */
    private function defaultIndexName(string $table, array $columns, string $type): string
    {
        $name = strtolower(str_replace('.', '_', $this->physicalTable($table)) . '_' . implode('_', $columns) . '_' . $type);
        $maxLength = $this->dialect->maxIdentifierLength();
        if ($maxLength !== null && strlen($name) > $maxLength) {
            $hash = '_' . substr(hash('xxh3', $name), 0, 8);

            return substr($name, 0, $maxLength - strlen($hash)) . $hash;
        }

        return $name;
    }

    /** @return list<array{type:string,columns:list<string>,name:?string}> */
    private function effectiveIndexes(Blueprint $blueprint): array
    {
        $indexes = $blueprint->indexes();
        foreach ($blueprint->columns() as $column) {
            if ($column->unique) {
                $indexes[] = ['type' => 'unique', 'columns' => [$column->name], 'name' => null];
            } elseif ($column->index) {
                $indexes[] = ['type' => 'index', 'columns' => [$column->name], 'name' => null];
            }
        }

        return $indexes;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function foreignAction(string $action): string
    {
        if (!in_array($action, self::FOREIGN_ACTIONS, true)) {
            throw SchemaException::invalid(sprintf('Unsupported foreign-key action "%s".', $action));
        }

        return $this->dialect->normalizeForeignAction($action);
    }

    private function physicalTable(string $table): string
    {
        return TablePrefixMapper::physicalTable($table, $this->tablePrefix);
    }

    /**
     * @param list<string> $declared
     * @throws SchemaException
     */
    private function validateCheckColumns(Blueprint $blueprint, array $declared): void
    {
        foreach ($blueprint->checks() as $predicate) {
            foreach ($predicate->columns() as $column) {
                if (!in_array($column, $declared, true)) {
                    throw SchemaException::invalid(sprintf('Unknown CHECK column "%s".', $column));
                }
            }
        }
    }

    /** @throws SchemaException */
    private function validateCreateDefinition(Blueprint $blueprint): void
    {
        if ($blueprint->columns() === []) {
            throw SchemaException::invalid('A new table requires at least one column.');
        }
        if (array_any($blueprint->columns(), static fn(ColumnDefinition $column): bool => $column->change)) {
            throw SchemaException::invalid('Columns cannot be marked change() while creating a table.');
        }
        $columnNames = array_map(static fn(ColumnDefinition $column): string => $column->name, $blueprint->columns());
        $this->validateCheckColumns($blueprint, $columnNames);
        $nullableColumns = array_map(
            static fn(ColumnDefinition $column): string => $column->name,
            array_filter($blueprint->columns(), static fn(ColumnDefinition $column): bool => $column->nullable && !$column->primary),
        );
        foreach ($blueprint->indexes() as $index) {
            $this->validateKeyColumns($index['columns'], $columnNames);
            if ($index['type'] === 'primary') {
                $nullableColumns = array_diff($nullableColumns, $index['columns']);
            }
        }
        foreach ($blueprint->foreignKeys() as $foreign) {
            $this->validateKeyColumns($foreign->columns, $columnNames);
            if (($foreign->onDelete === 'SET NULL' || $foreign->onUpdate === 'SET NULL')
                && array_diff($foreign->columns, $nullableColumns) !== []) {
                throw SchemaException::invalid('SET NULL requires nullable foreign key columns.');
            }
        }
    }

    /**
     * @param list<string> $columns
     * @param list<string>|null $declared
     * @throws SchemaException
     */
    private function validateKeyColumns(array $columns, ?array $declared = null): void
    {
        if ($columns === [] || count(array_unique($columns)) !== count($columns)) {
            throw SchemaException::invalid('Key columns must be nonempty and distinct.');
        }
        foreach ($columns as $column) {
            Blueprint::assertUnqualifiedIdentifier($column);
            if ($declared !== null && !in_array($column, $declared, true)) {
                throw SchemaException::invalid(sprintf('Invalid key column "%s".', $column));
            }
        }
    }

    /** @throws SchemaException */
    private function validateObjectNames(Blueprint $blueprint): void
    {
        $indexes = [];
        foreach ($this->effectiveIndexes($blueprint) as $index) {
            if ($index['type'] !== 'primary') {
                $indexes[] = $index['name'] ?? $this->defaultIndexName($blueprint->table, $index['columns'], $index['type']);
            }
        }
        $foreignKeys = array_map(
            fn(ForeignKeyDefinition $foreign): string => $foreign->name ?? $this->defaultIndexName($blueprint->table, $foreign->columns, 'foreign'),
            $blueprint->foreignKeys(),
        );
        if (count(array_unique($indexes)) !== count($indexes) || count(array_unique($foreignKeys)) !== count($foreignKeys)) {
            throw SchemaException::invalid('Duplicate schema object names; use distinct explicit index or foreign key names.');
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function wrap(string $identifier): string
    {
        return $this->dialect->wrap($identifier);
    }

    /** @param list<string> $identifiers */
    private function wrapList(array $identifiers): string
    {
        return implode(', ', array_map($this->wrap(...), $identifiers));
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function wrapTable(string $table): string
    {
        return $this->wrap($this->physicalTable($table));
    }
}
