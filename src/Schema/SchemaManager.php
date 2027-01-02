<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\SqlStatementInspector;
use Infocyph\DBLayer\Driver\Support\TablePrefixMapper;
use Infocyph\DBLayer\Exceptions\MigrationException;
use Infocyph\DBLayer\Exceptions\SchemaException;
use PDO;
use Throwable;

/**
 * @phpstan-import-type ColumnRow from SchemaColumnCatalog
 * @psalm-import-type ColumnRow from SchemaColumnCatalog
 * @phpstan-import-type CheckRow from SchemaCheckCatalog
 * @psalm-import-type CheckRow from SchemaCheckCatalog
 * @phpstan-import-type ForeignMember from SchemaForeignKeyCatalog
 * @psalm-import-type ForeignMember from SchemaForeignKeyCatalog
 * @phpstan-import-type IndexMember from SchemaIndexCatalog
 * @psalm-import-type IndexMember from SchemaIndexCatalog
 * @phpstan-import-type SemanticMember from SchemaIndexCatalog
 * @psalm-import-type SemanticMember from SchemaIndexCatalog
 */
final readonly class SchemaManager
{
    private SchemaGrammar $grammar;

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws SchemaException
     */
    public function __construct(private Connection $connection)
    {
        $this->grammar = new SchemaGrammar($connection->getDriverName(), $connection->getTablePrefix());
    }

    /**
     * Compare exact native CHECK text and explicitly requested catalog flags.
     *
     * @param array<array-key,mixed> $expected
     * @return list<array{attribute:string,expected:string|bool,actual:string|bool|null}>
     * @throws \Throwable
     */
    public function compareCheck(string $table, string $name, array $expected): array
    {
        return SchemaCheckComparison::compare($this->inspectChecks($table), $name, $expected);
    }

    /**
     * Compare the complete native CHECK inventory against a CREATE Blueprint.
     * SQLite is exact; network engines use a restricted expression grammar.
     * Column attributes and historical row validation are separate concerns.
     *
     * @return array{status:'equivalent'|'mismatch'|'unsupported',differences:list<array{attribute:string,name:?string,reason:'mismatch'|'unsupported',expected:string|bool|null,actual:string|bool|null}>}
     * @throws Throwable
     */
    public function compareCheckSemantics(string $table, callable $definition): array
    {
        $blueprint = new Blueprint($table, true);
        $definition($blueprint);
        $driver = $this->grammar->driver();
        if ($driver !== 'sqlite') {
            return $this->compareNetworkChecks($blueprint, $driver);
        }
        $expected = $this->grammar->sqliteCheckExpectations($blueprint);
        $writer = $this->connection->getPdo();

        try {
            $columns = $this->readColumns($table, $writer, semantic: true);
            $actual = SQLiteTableDefinitionScanner::checks(SQLiteStoredTable::definition(
                $this->connection,
                $columns[0]['namespace'],
                $columns[0]['table'],
                $writer,
            ));
        } catch (SchemaException $failure) {
            return SQLiteCheckInventoryComparison::unsupported('catalog', 'readable SQLite table definition', $failure->getMessage());
        }
        $session = SchemaSessionCatalog::read($this->connection, $writer);

        return SQLiteCheckInventoryComparison::compare(
            $expected,
            $actual,
            $session['checkConstraints'],
            array_map(static fn(ColumnDefinition $column): string => $column->name, $blueprint->columns()),
            array_column($columns, 'name'),
        );
    }

    /**
     * Compare explicit native column attributes; unknown metadata is a difference.
     *
     * @param array<array-key,mixed> $expected
     * @return list<array{column:string,attribute:string,reason:'missing'|'unknown'|'mismatch',expected:string|int|bool,actual:string|int|bool|null}>
     * @throws \Throwable
     */
    public function compareColumns(string $table, array $expected): array
    {
        return SchemaColumnComparison::compare($this->inspectColumns($table), $expected);
    }

    /**
     * Compare one unambiguous ordered foreign key definition.
     *
     * @param array<array-key,mixed> $expected
     * @return list<array{attribute:string,expected:list<string|bool>,actual:list<string|bool|null>|null}>
     * @throws \Throwable
     */
    public function compareForeignKeyColumns(string $table, array $expected): array
    {
        return SchemaForeignKeyComparison::compare($this->inspectForeignKeyColumns($table), $expected);
    }

    /**
     * Compare a named simple index's observable key definition.
     *
     * @param array<array-key,mixed> $expected
     * @return list<array{attribute:string,expected:bool|list<string|null>,actual:bool|list<string|null>|null}>
     * @throws \Throwable
     */
    public function compareIndexColumns(string $table, string $index, array $expected, bool $unique = false, bool $requireUsable = false): array
    {
        return SchemaKeyComparison::index($this->inspectIndexColumns($table), $index, $expected, $unique, $requireUsable);
    }

    /**
     * Compare a simple named Blueprint index against native semantic evidence.
     * Collation is relative to the current column declaration; unknown evidence never matches.
     *
     * @param array<array-key,mixed> $expected
     * @return array{status:'equivalent'|'mismatch'|'unsupported',differences:list<array{attribute:string,ordinal:?int,reason:'mismatch'|'unsupported',expected:bool|int|string|list<string|null>|null,actual:bool|int|string|list<string|null>|null}>}
     * @throws Throwable
     */
    public function compareIndexSemantics(string $table, string $index, array $expected, bool $unique = false): array
    {
        Blueprint::assertUnqualifiedIdentifier($index);
        SchemaKeyComparison::validateColumns($expected);
        if ($expected === []) {
            throw SchemaException::invalid('Expected index columns cannot be empty.');
        }

        return SchemaIndexSemanticComparison::index($this->grammar->driver(), $this->inspectIndexSemantics($table), $index, $expected, $unique);
    }

    /**
     * Compare ordered logical primary key columns, including an empty key.
     *
     * @param array<array-key,mixed> $expected
     * @return list<array{attribute:string,expected:list<string>,actual:list<string>}>
     * @throws \Throwable
     */
    public function comparePrimaryKeyColumns(string $table, array $expected): array
    {
        return SchemaKeyComparison::primary($this->inspectPrimaryKeyColumns($table), $expected);
    }

    /**
     * Compare a declared non-empty primary key, including an implicit SQLite rowid alias.
     *
     * @param array<array-key,mixed> $expected
     * @return array{status:'equivalent'|'mismatch'|'unsupported',differences:list<array{attribute:string,ordinal:?int,reason:'mismatch'|'unsupported',expected:bool|int|string|list<string|null>|null,actual:bool|int|string|list<string|null>|null}>}
     * @throws Throwable
     */
    public function comparePrimaryKeySemantics(string $table, array $expected): array
    {
        SchemaKeyComparison::validateColumns($expected);
        if ($expected === []) {
            throw SchemaException::invalid('Expected primary key columns cannot be empty.');
        }

        return SchemaIndexSemanticComparison::primary($this->grammar->driver(), $this->inspectPrimaryKeySemantics($table), $expected);
    }

    public function connection(): Connection
    {
        return $this->connection;
    }

    /**
     * @param (\Closure():void)|null $assertNamespace
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function create(string $table, callable $definition, ?PDO $writer = null, ?\Closure $assertNamespace = null): void
    {
        $this->execute($this->build($table, true, $definition), [$table], $writer, $assertNamespace);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function drop(string $table): void
    {
        $this->execute([$this->grammar->compileDrop($table)], [$table]);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     * @throws \Throwable
     */
    public function dropAllTables(bool $authorized = false): void
    {
        if (!$authorized) {
            throw MigrationException::destructiveDenied('drop-all-tables');
        }
        if ($this->connection->getTablePrefix() !== '') {
            throw SchemaException::invalid('Bulk schema reset requires an unprefixed dedicated connection; use explicit migrations for prefixed tables.');
        }
        $session = SchemaResetSession::capture($this->connection);
        $namespace = $this->defaultTableNamespace($session->writer());
        $tables = $this->readTables($session->writer(), $namespace);
        if ($tables === []) {
            return;
        }
        $targets = $this->qualifiedTables($tables, $namespace);
        $statements = $this->grammar->compileBulkDrop($targets);
        $dependencies = SchemaResetDependencies::prepare($this->connection, $targets, $session->writer());
        $preparation = $this->grammar->driver() === 'mssql' ? $dependencies : $this->grammar->beforeDropAllStatements();
        $session->assertPinned($this->connection);

        $this->withInvalidation([...$tables, ...$targets], function () use ($statements, $session, $preparation): void {
            $this->executeBulkReset($statements, $session, $preparation);
        });
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function dropIfExists(string $table): void
    {
        $this->execute([$this->grammar->compileDrop($table, true)], [$table]);
    }

    /**
     * @internal
     * @param non-empty-list<string> $tables
     * @param (\Closure():void)|null $assertNamespace
     * @throws Throwable
     */
    public function executeMigrationDdl(string $sql, array $tables, ?PDO $writer = null, ?\Closure $assertNamespace = null): void
    {
        if ($writer === null && !$this->connection->isPretending()) {
            throw SchemaException::invalid('Native migration DDL requires an owned writer.');
        }
        if (!in_array(SqlStatementInspector::leadingStatementKeyword($sql), ['CREATE', 'ALTER', 'DROP'], true)) {
            throw SchemaException::invalid('Native migration DDL requires a CREATE, ALTER, or DROP statement.');
        }
        $this->execute([$sql], $tables, $writer, $assertNamespace);
    }

    /**
     * @param (\Closure():void)|null $assertNamespace
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function hasColumn(string $table, string $column, ?PDO $writer = null, ?\Closure $assertNamespace = null): bool
    {
        Blueprint::assertIdentifier($table);
        Blueprint::assertUnqualifiedIdentifier($column);
        [$namespace, $table] = $this->splitQualifiedTable($this->physicalTable($table));
        $query = $this->grammar->columnExistsQuery($namespace, $table, $column, $this->connection->getDatabaseName());
        $rows = $this->connection->selectSchemaRows($query['sql'], $query['bindings'], $writer, $assertNamespace);
        if ($query['key'] === null) {
            return $rows !== [];
        }

        return $this->containsSchemaValue($rows, $query['key'], $query['value']);
    }

    /**
     * @param (\Closure():void)|null $assertNamespace
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function hasTable(string $table, ?PDO $writer = null, ?\Closure $assertNamespace = null): bool
    {
        Blueprint::assertIdentifier($table);
        [$namespace, $table] = $this->splitQualifiedTable($this->physicalTable($table));
        $query = $this->grammar->tableExistsQuery($namespace, $table, $this->connection->getDatabaseName());
        $rows = $this->connection->selectSchemaRows($query['sql'], $query['bindings'], $writer, $assertNamespace);
        if ($query['key'] === null) {
            return $rows !== [];
        }

        return $this->containsSchemaValue($rows, $query['key'], $query['value']);
    }

    /**
     * Inspect native CHECK definitions, including explicit SQLite declarations.
     *
     * @return list<CheckRow>
     * @throws \Throwable
     */
    public function inspectChecks(string $table): array
    {
        return $this->readTableCatalog($table, SchemaCheckCatalog::read(...));
    }

    /**
     * Inspect native column metadata for an ordinary table. SQLite resolves
     * unqualified names in native search order; qualify for exact identity.
     *
     * @return non-empty-list<ColumnRow>
     * @throws \Throwable
     */
    public function inspectColumns(string $table): array
    {
        return $this->readColumns($table, $this->connection->getPdo());
    }

    /**
     * Inspect ordered foreign key members and native constraint state.
     *
     * @return list<ForeignMember>
     * @throws \Throwable
     */
    public function inspectForeignKeyColumns(string $table): array
    {
        return $this->readTableCatalog($table, SchemaForeignKeyCatalog::read(...));
    }

    /**
     * Inspect physical index members (not a full uniqueness certificate).
     *
     * @return list<IndexMember>
     * @throws \Throwable
     */
    public function inspectIndexColumns(string $table): array
    {
        return $this->readTableCatalog($table, SchemaIndexCatalog::read(...));
    }

    /**
     * Inspect native physical index semantics. Null attributes are not proof of equivalence.
     * Supports all five native engines; implicit SQLite rowid keys are not physical indexes.
     *
     * @return list<SemanticMember>
     * @throws \Throwable
     */
    public function inspectIndexSemantics(string $table): array
    {
        $writer = $this->connection->getPdo();

        return SchemaIndexCatalog::readSemantics($this->connection, $this->readColumns($table, $writer, semantic: true), $writer);
    }

    /**
     * Inspect the logical primary key in declared key order.
     *
     * @return list<string>
     * @throws \Throwable
     */
    public function inspectPrimaryKeyColumns(string $table): array
    {
        return $this->readTableCatalog($table, SchemaIndexCatalog::primaryColumns(...));
    }

    /**
     * Inspect the logical primary key with physical member evidence or a proven SQLite rowid alias.
     *
     * @return array{columns:list<string>,implicitRowid:bool,members:list<SemanticMember>}
     * @throws \Throwable
     */
    public function inspectPrimaryKeySemantics(string $table): array
    {
        $writer = $this->connection->getPdo();

        return SchemaIndexCatalog::primarySemantics($this->connection, $this->readColumns($table, $writer, semantic: true), $writer);
    }

    /**
     * Inspect current writer session integrity controls, not a table certificate.
     *
     * @return array{foreignKeyChecks:?bool,checkConstraints:?bool,uniqueChecks:?bool,originTriggers:?bool}
     * @throws \Throwable
     */
    public function inspectSessionIntegrity(): array
    {
        return SchemaSessionCatalog::read($this->connection);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function rename(string $from, string $to): void
    {
        $this->execute([$this->grammar->compileRename($from, $to)], [$from, $to]);
    }

    /**
     * Capture native table metadata on one writer while the schema is quiescent.
     *
     * @param list<string>|null $tables Null selects the visible base tables in the current schema or catalog.
     * @return array{driver:string,tables:array<string,array{columns:non-empty-list<ColumnRow>,primaryKey:array{columns:list<string>,implicitRowid:bool,members:list<SemanticMember>},indexes:list<SemanticMember>,foreignKeys:list<ForeignMember>,checks:list<CheckRow>}>}
     * @throws Throwable
     */
    public function snapshot(?array $tables = null): array
    {
        $writer = $this->connection->getPdo();
        $inventory = [];
        foreach ($tables ?? $this->snapshotTables($writer) as $table) {
            $columns = $this->readColumns($table, $writer, semantic: true);
            $namespace = $columns[0]['namespace'];
            $physical = $columns[0]['table'];
            $indexes = SchemaIndexCatalog::readSemantics($this->connection, $columns, $writer);
            $inventory[$namespace . '.' . $physical] = [
                'columns' => $columns,
                'primaryKey' => SchemaIndexCatalog::primarySemantics($this->connection, $columns, $writer, $indexes),
                'indexes' => $indexes,
                'foreignKeys' => SchemaForeignKeyCatalog::read($this->connection, $namespace, $physical, $writer),
                'checks' => SchemaCheckCatalog::read($this->connection, $namespace, $physical, $writer),
            ];
        }
        ksort($inventory, SORT_STRING);

        return ['driver' => $this->grammar->driver(), 'tables' => $inventory];
    }

    public function supportsTransactionalDdl(): bool
    {
        return $this->grammar->supportsTransactionalDdl();
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function table(string $table, callable $definition): void
    {
        $blueprint = new Blueprint($table, false);
        $definition($blueprint);
        $statements = $this->grammar->compile($blueprint);
        $targets = $this->guardedDropTargets($statements, $blueprint->commands());
        if ($targets !== [] && !$this->connection->isPretending()) {
            [$namespace, $physical] = $this->splitQualifiedTable($this->physicalTable($table));
            $this->withInvalidation([$table], function () use ($namespace, $physical, $statements, $targets): void {
                $identity = $namespace === null ? $physical : $namespace . '.' . $physical;
                $this->executeGuardedAlter($namespace, $physical, $identity, $statements, $targets);
            });

            return;
        }
        $this->execute($statements, [$table]);
    }

    /**
     * @return list<string>
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function tables(): array
    {
        return $this->readTables();
    }

    /**
     * @return non-empty-list<string>
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function toSql(string $table, bool $creating, callable $definition): array
    {
        return $this->build($table, $creating, $definition);
    }

    /**
     * @return non-empty-list<string>
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function build(string $table, bool $creating, callable $definition): array
    {
        $blueprint = new Blueprint($table, $creating);
        $definition($blueprint);

        return $this->grammar->compile($blueprint);
    }

    /**
     * @return array{status:'equivalent'|'mismatch'|'unsupported',differences:list<array{attribute:string,name:?string,reason:'mismatch'|'unsupported',expected:string|bool|null,actual:string|bool|null}>}
     * @throws Throwable
     */
    private function compareNetworkChecks(Blueprint $blueprint, string $driver): array
    {
        $expected = $this->grammar->networkCheckExpectations($blueprint);
        $writer = $this->connection->getPdo();

        try {
            $columns = $this->readColumns($blueprint->table, $writer, semantic: true);
            $actual = SchemaCheckCatalog::readSemantics($this->connection, $columns[0]['namespace'], $columns[0]['table'], $writer);
        } catch (SchemaException $failure) {
            return SQLiteCheckInventoryComparison::unsupported('catalog', 'readable native CHECK inventory', $failure->getMessage());
        }

        return NetworkCheckInventoryComparison::compare(
            $driver,
            $expected,
            $actual,
            array_map(static fn(ColumnDefinition $column): string => $column->name, $blueprint->columns()),
            array_column($columns, 'name'),
        );
    }

    /**
     * @param list<array<string,mixed>> $rows
     */
    private function containsSchemaValue(array $rows, string $key, mixed $value): bool
    {
        return array_any($rows, fn($row) => ($row[$key] ?? null) === $value);
    }

    /** @throws Throwable */
    private function defaultTableNamespace(PDO $writer): ?string
    {
        $namespace = match ($this->grammar->driver()) {
            'sqlite' => 'main',
            'pgsql' => $this->connection->selectSchemaRows('SELECT current_schema() AS namespace_name', [], $writer)[0]['namespace_name'] ?? null,
            'mysql', 'mariadb' => $this->connection->getDatabaseName(),
            'mssql' => null,
            default => throw SchemaException::invalid('Unknown native table namespace.'),
        };
        if ($this->grammar->driver() === 'mssql') {
            return null;
        }
        if (!is_string($namespace) || $namespace === '') {
            throw SchemaException::invalid('Cannot resolve the native table namespace.');
        }
        Blueprint::assertUnqualifiedIdentifier($namespace);

        return $namespace;
    }

    /**
     * @param non-empty-list<string> $statements
     * @param list<string> $tables
     * @param (\Closure():void)|null $assertNamespace
     * @throws \Throwable
     */
    private function execute(array $statements, array $tables, ?PDO $writer = null, ?\Closure $assertNamespace = null): void
    {
        $this->withInvalidation($tables, function () use ($statements, $writer, $assertNamespace): void {
            foreach ($statements as $statement) {
                if ($writer !== null) {
                    $this->connection->executePinnedSchemaStatement($statement, $writer, $assertNamespace);
                } else {
                    $this->connection->statement($statement);
                }
            }
        });
    }

    /**
     * @param list<string> $statements
     * @param list<string> $preparation
     * @throws Throwable
     */
    private function executeBulkReset(array $statements, SchemaResetSession $session, array $preparation): void
    {
        try {
            foreach ($preparation as $statement) {
                $session->execute($this->connection, $statement);
            }
            $session->assertPreparation();
            foreach ($statements as $statement) {
                $session->execute($this->connection, $statement);
            }
        } catch (Throwable $primary) {
            try {
                $session->restore();
            } catch (Throwable $cleanup) {
                throw MigrationException::cleanupAlsoFailed($primary, $cleanup);
            }

            throw $primary;
        }
        $session->restore();
    }

    /**
     * @param non-empty-list<string> $statements
     * @param array<int,array{type:string,name:string,to?:string}> $targets
     * @throws Throwable
     */
    private function executeGuardedAlter(?string $namespace, string $physical, string $identity, array $statements, array $targets): void
    {
        if ($this->grammar->driver() === 'pgsql') {
            PostgreSQLConstraintDrop::execute($this->connection, $identity, $statements, $targets);

            return;
        }
        if ($this->grammar->driver() === 'mssql') {
            SQLServerConstraintDrop::execute($this->connection, $identity, $statements, $targets);

            return;
        }
        if ($this->grammar->driver() === 'mariadb' && array_any($targets, static fn(array $target): bool => $target['type'] === 'dropCheck')) {
            if (count($statements) !== 1 || !isset($targets[0])) {
                throw SchemaException::invalid('MariaDB guarded CHECK removal must be a standalone ALTER operation.');
            }
            $this->connection->executeMariaDBCheckDrop($namespace, $physical, $targets[0]['name']);

            return;
        }
        if (in_array($this->grammar->driver(), ['mysql', 'mariadb'], true)) {
            $this->executeMySqlFamilyAlter($namespace, $statements);

            return;
        }
        SQLiteConstraintDrop::execute($this->connection, $namespace, $physical, $statements, $targets);
    }

    /**
     * @param non-empty-list<string> $statements
     * @throws Throwable
     */
    private function executeMySqlFamilyAlter(?string $namespace, array $statements): void
    {
        $writer = $this->connection->getPdo();
        $database = $namespace === null ? $this->connection->mysqlSchemaNamespace($writer) : null;
        $assertNamespace = $database === null ? null : function () use ($writer, $database): void {
            if ($this->connection->mysqlSchemaNamespace($writer) !== $database) {
                throw SchemaException::invalid('Native constraint removal lost its original database namespace.');
            }
        };
        foreach ($statements as $statement) {
            $this->connection->executePinnedSchemaStatement($statement, $writer, $assertNamespace);
        }
    }

    /**
     * Alter commands follow column, index and new constraint statements.
     *
     * @param non-empty-list<string> $statements
     * @param list<array{type:string,from?:string,to?:string,name?:string}> $commands
     * @return array<int,array{type:string,name:string,to?:string}>
     */
    private function guardedDropTargets(array $statements, array $commands): array
    {
        $kinds = match ($this->grammar->driver()) {
            'sqlite' => ['dropCheck', 'dropForeign', 'dropIndex', 'dropUnique'],
            'pgsql' => ['dropCheck', 'dropForeign', 'dropPrimary', 'dropIndex', 'dropUnique', 'renameIndex'],
            'mssql', 'mysql', 'mariadb' => ['dropCheck', 'dropForeign', 'dropPrimary'],
            default => [],
        };
        if ($kinds === []) {
            return [];
        }
        $offset = count($statements) - count($commands);
        $targets = [];
        foreach ($commands as $index => $command) {
            if (in_array($command['type'], $kinds, true)) {
                $target = ['type' => $command['type'], 'name' => $command['name'] ?? $command['from'] ?? ''];
                if (isset($command['to'])) {
                    $target['to'] = $command['to'];
                }
                $targets[$offset + $index] = $target;
            }
        }

        return $targets;
    }

    /**
     * @param list<string> $tables
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     */
    private function invalidateTables(array $tables): void
    {
        $tags = array_map(
            fn(string $table): string => $this->connection->cacheTableTag($table),
            array_values(array_unique($tables)),
        );
        $this->connection->invalidateQueryCacheTagsAfterCommit($tags);
    }

    private function physicalTable(string $table): string
    {
        return TablePrefixMapper::physicalTable($table, $this->connection->getTablePrefix());
    }

    /**
     * @param list<string> $tables
     * @return list<string>
     * @throws Throwable
     */
    private function qualifiedTables(array $tables, ?string $namespace): array
    {
        if ($namespace === null) {
            return $tables;
        }
        foreach ($tables as $table) {
            Blueprint::assertUnqualifiedIdentifier($table);
        }

        return array_map(static fn(string $table): string => $namespace . '.' . $table, $tables);
    }

    /**
     * @return non-empty-list<ColumnRow>
     * @throws Throwable
     */
    private function readColumns(string $table, PDO $writer, bool $semantic = false): array
    {
        Blueprint::assertIdentifier($table);
        [$namespace, $physical] = $this->splitQualifiedTable($this->physicalTable($table));
        $columns = SchemaColumnCatalog::read($this->connection, $namespace, $physical, $writer, $semantic);
        if (!$semantic) {
            return $columns;
        }
        $identity = [$columns[0]['namespace'], $columns[0]['table']];
        SchemaSemanticVisibility::assertComplete($this->connection, [$namespace, $physical], $identity, $writer);
        $names = [];
        foreach ($columns as $column) {
            if ([$column['namespace'], $column['table']] !== $identity || isset($names[$column['name']])) {
                throw SchemaException::invalid('Ambiguous native table column metadata.');
            }
            $names[$column['name']] = true;
        }

        return $columns;
    }

    /**
     * @template T
     * @param callable(Connection,string,string,PDO):T $read
     * @return T
     * @throws Throwable
     */
    private function readTableCatalog(string $table, callable $read): mixed
    {
        $writer = $this->connection->getPdo();
        $column = $this->readColumns($table, $writer)[0];

        return $read($this->connection, $column['namespace'], $column['table'], $writer);
    }

    /**
     * @return list<string>
     * @throws Throwable
     */
    private function readTables(?PDO $writer = null, ?string $namespace = null, ?string $database = null): array
    {
        $query = $namespace !== null && $this->grammar->driver() === 'pgsql'
            ? ['sql' => 'SELECT tablename FROM pg_catalog.pg_tables WHERE schemaname = ?', 'bindings' => [$namespace], 'key' => 'tablename']
            : $this->grammar->tablesQuery($database ?? $namespace ?? $this->connection->getDatabaseName());
        $key = $query['key'];
        $tables = [];
        foreach ($this->connection->selectSchemaRows($query['sql'], $query['bindings'], $writer) as $row) {
            $name = $row[$key] ?? null;
            if (!is_string($name)) {
                throw SchemaException::invalid(sprintf('Database returned an invalid table name for key "%s".', $key));
            }
            $tables[] = $name;
        }

        return $tables;
    }

    /**
     * @return list<string>
     * @throws Throwable
     */
    private function snapshotTables(PDO $writer): array
    {
        $driver = $this->grammar->driver();
        if ($driver === 'mssql') {
            $database = $this->connection->selectSchemaRows('SELECT DB_NAME() AS catalog_name', [], $writer)[0]['catalog_name'] ?? null;
            if (!is_string($database) || $database === '') {
                throw SchemaException::invalid('Cannot resolve the SQL Server snapshot catalog.');
            }

            return $this->readTables($writer, database: $database);
        }

        $namespace = in_array($driver, ['mysql', 'mariadb'], true)
            ? $this->connection->mysqlSchemaNamespace($writer)
            : $this->defaultTableNamespace($writer);

        return $this->qualifiedTables($this->readTables($writer, $namespace), $namespace);
    }

    /** @return array{0:string|null,1:string} */
    private function splitQualifiedTable(string $table): array
    {
        $parts = explode('.', $table);
        if (count($parts) === 1) {
            return [null, $parts[0]];
        }
        $name = array_pop($parts);

        return [implode('.', $parts), $name];
    }

    /**
     * @param list<string> $tables
     * @throws Throwable
     */
    private function withInvalidation(array $tables, callable $operation): void
    {
        try {
            $operation();
        } catch (Throwable $primary) {
            try {
                $this->invalidateTables($tables);
            } catch (Throwable $cleanup) {
                throw MigrationException::cleanupAlsoFailed($primary, $cleanup);
            }

            throw $primary;
        }
        $this->invalidateTables($tables);
    }
}
