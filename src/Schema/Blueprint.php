<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Exceptions\SchemaException;

final class Blueprint
{
    /** @var array<string, CheckPredicate> */
    private array $checks = [];

    /** @var list<ColumnDefinition> */
    private array $columns = [];

    /** @var list<array{type:string,from?:string,to?:string,name?:string}> */
    private array $commands = [];

    /** @var list<ForeignKeyDefinition> */
    private array $foreignKeys = [];

    /** @var list<array{type:string,columns:list<string>,name:?string}> */
    private array $indexes = [];

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function __construct(
        public readonly string $table,
        public readonly bool $creating = false,
    ) {
        self::assertIdentifier($table);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public static function assertIdentifier(string $identifier): void
    {
        self::validatedIdentifier($identifier);
    }

    /** @throws SchemaException */
    public static function assertUnqualifiedIdentifier(string $identifier): void
    {
        self::assertIdentifier($identifier);
        if (str_contains($identifier, '.')) {
            throw SchemaException::invalid(sprintf('Expected an unqualified schema identifier, got "%s".', $identifier));
        }
    }

    /**
     * Return a validated schema identifier, with every qualified segment checked.
     * Only ASCII identifier characters and qualified-name separators survive.
     *
     * @psalm-taint-escape sql
     * @throws SchemaException
     */
    public static function validatedIdentifier(string $identifier): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*$/D', $identifier) !== 1) {
            throw SchemaException::invalid(sprintf('Invalid schema identifier "%s".', $identifier));
        }

        return $identifier;
    }

    /** @throws SchemaException */
    public function bigIncrements(string $name = 'id'): ColumnDefinition
    {
        return $this->bigInteger($name)->unsigned()->autoIncrement()->primary();
    }

    /** @throws SchemaException */
    public function bigInteger(string $name): ColumnDefinition
    {
        return $this->addColumn('bigInteger', $name);
    }

    /** @throws SchemaException */
    public function binary(string $name, ?int $length = null): ColumnDefinition
    {
        if ($length !== null && ($length < 1 || $length > 8000)) {
            throw SchemaException::invalid('Bounded binary length must be between 1 and 8000 bytes.');
        }

        return $this->addColumn('binary', $name, $length);
    }

    /** @throws SchemaException */
    public function boolean(string $name): ColumnDefinition
    {
        return $this->addColumn('boolean', $name);
    }

    /** @throws SchemaException */
    public function char(string $name, int $length = 1): ColumnDefinition
    {
        $this->assertPositive($length, 'Character length');

        return $this->addColumn('char', $name, $length);
    }

    /** @throws SchemaException */
    public function check(string $name, CheckPredicate $predicate): void
    {
        self::assertUnqualifiedIdentifier($name);
        if (isset($this->checks[$name])) {
            throw SchemaException::invalid('Duplicate CHECK constraint name.');
        }
        $this->checks[$name] = $predicate;
    }

    /** @return array<string, CheckPredicate> */
    public function checks(): array
    {
        return $this->checks;
    }

    /** @return list<ColumnDefinition> */
    public function columns(): array
    {
        return $this->columns;
    }

    /** @return list<array{type:string,from?:string,to?:string,name?:string}> */
    public function commands(): array
    {
        return $this->commands;
    }

    /** @throws SchemaException */
    public function date(string $name): ColumnDefinition
    {
        return $this->addColumn('date', $name);
    }

    /** @throws SchemaException */
    public function dateTime(string $name, int $precision = 0): ColumnDefinition
    {
        $this->assertTemporalPrecision($precision);

        return $this->addColumn('dateTime', $name, precision: $precision);
    }

    /** @throws SchemaException */
    public function dateTimeTz(string $name, int $precision = 0): ColumnDefinition
    {
        $this->assertTemporalPrecision($precision);

        return $this->addColumn('dateTimeTz', $name, precision: $precision);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function decimal(string $name, int $precision = 8, int $scale = 2): ColumnDefinition
    {
        if ($precision < 1 || $scale < 0 || $scale > $precision) {
            throw SchemaException::invalid('Decimal precision must be positive and scale must be between zero and precision.');
        }

        return $this->addColumn('decimal', $name, precision: $precision, scale: $scale);
    }

    /** @throws SchemaException */
    public function double(string $name): ColumnDefinition
    {
        return $this->addColumn('double', $name);
    }

    /** @throws SchemaException */
    public function dropCheck(string $name): void
    {
        self::assertUnqualifiedIdentifier($name);
        if ($this->creating) {
            throw SchemaException::invalid('Cannot drop CHECK while creating a table.');
        }
        $this->commands[] = ['type' => 'dropCheck', 'name' => $name];
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function dropColumn(string ...$columns): void
    {
        if ($columns === []) {
            throw SchemaException::invalid('At least one column is required for dropColumn().');
        }

        foreach ($columns as $column) {
            self::assertUnqualifiedIdentifier($column);
            $this->commands[] = ['type' => 'dropColumn', 'name' => $column];
        }
    }

    /** @throws SchemaException */
    public function dropForeign(string $name): void
    {
        self::assertUnqualifiedIdentifier($name);
        $this->commands[] = ['type' => 'dropForeign', 'name' => $name];
    }

    /** @throws SchemaException */
    public function dropIndex(string $name): void
    {
        self::assertIdentifier($name);
        $this->commands[] = ['type' => 'dropIndex', 'name' => $name];
    }

    /** @throws SchemaException */
    public function dropNotNull(string $column): void
    {
        $this->alterNullability($column, true);
    }

    /** @throws SchemaException */
    public function dropPrimary(?string $name = null): void
    {
        if ($name !== null) {
            self::assertUnqualifiedIdentifier($name);
        }

        $command = ['type' => 'dropPrimary'];
        if ($name !== null) {
            $command['name'] = $name;
        }

        $this->commands[] = $command;
    }

    /** @throws SchemaException */
    public function dropRememberToken(): void
    {
        $this->dropColumn('remember_token');
    }

    /** @throws SchemaException */
    public function dropSoftDeletes(string $name = 'deleted_at'): void
    {
        $this->dropColumn($name);
    }

    /** @throws SchemaException */
    public function dropTimestamps(): void
    {
        $this->dropColumn('created_at', 'updated_at');
    }

    /** @throws SchemaException */
    public function dropUnique(string $name): void
    {
        self::assertIdentifier($name);
        $this->commands[] = ['type' => 'dropUnique', 'name' => $name];
    }

    /**
     * @param list<string> $allowed
     * @throws SchemaException
     */
    public function enum(string $name, array $allowed): ColumnDefinition
    {
        return $this->addChoiceColumn('enum', $name, $allowed);
    }

    /** @throws SchemaException */
    public function float(string $name): ColumnDefinition
    {
        return $this->addColumn('float', $name);
    }

    /**
     * @param string|list<string> $columns
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function foreign(string|array $columns, ?string $name = null): ForeignKeyDefinition
    {
        $resolved = is_array($columns) ? $columns : [$columns];
        $this->assertIdentifiers($resolved);

        if ($resolved === []) {
            throw SchemaException::invalid('A foreign key requires at least one column.');
        }

        $foreign = new ForeignKeyDefinition($resolved);
        $foreign->name = $name;
        $this->foreignKeys[] = $foreign;

        return $foreign;
    }

    /** @throws SchemaException */
    public function foreignId(string $name): ColumnDefinition
    {
        return $this->unsignedBigInteger($name);
    }

    /** @return list<ForeignKeyDefinition> */
    public function foreignKeys(): array
    {
        return $this->foreignKeys;
    }

    /** @throws SchemaException */
    public function foreignUlid(string $name): ColumnDefinition
    {
        return $this->ulid($name);
    }

    /** @throws SchemaException */
    public function foreignUuid(string $name): ColumnDefinition
    {
        return $this->uuid($name);
    }

    /** @throws SchemaException */
    public function geography(string $name, string $subtype = 'geometry', int $srid = 4326): ColumnDefinition
    {
        return $this->addSpatialColumn('geography', $name, $subtype, $srid);
    }

    /** @throws SchemaException */
    public function geometry(string $name, string $subtype = 'geometry', int $srid = 0): ColumnDefinition
    {
        return $this->addSpatialColumn('geometry', $name, $subtype, $srid);
    }

    /** @throws SchemaException */
    public function id(string $name = 'id'): ColumnDefinition
    {
        return $this->bigIncrements($name);
    }

    /** @throws SchemaException */
    public function increments(string $name = 'id'): ColumnDefinition
    {
        return $this->integer($name)->unsigned()->autoIncrement()->primary();
    }

    /**
     * @param string|list<string> $columns
     * @throws SchemaException
     */
    public function index(string|array $columns, ?string $name = null): void
    {
        $this->addIndex('index', $columns, $name);
    }

    /** @return list<array{type:string,columns:list<string>,name:?string}> */
    public function indexes(): array
    {
        return $this->indexes;
    }

    /** @throws SchemaException */
    public function integer(string $name): ColumnDefinition
    {
        return $this->addColumn('integer', $name);
    }

    /** @throws SchemaException */
    public function ipAddress(string $name): ColumnDefinition
    {
        return $this->addColumn('ipAddress', $name);
    }

    /** @throws SchemaException */
    public function json(string $name): ColumnDefinition
    {
        return $this->addColumn('json', $name);
    }

    /** @throws SchemaException */
    public function jsonb(string $name): ColumnDefinition
    {
        return $this->addColumn('jsonb', $name);
    }

    /** @throws SchemaException */
    public function longText(string $name): ColumnDefinition
    {
        return $this->addColumn('longText', $name);
    }

    /** @throws SchemaException */
    public function macAddress(string $name): ColumnDefinition
    {
        return $this->addColumn('macAddress', $name);
    }

    /** @throws SchemaException */
    public function mediumIncrements(string $name = 'id'): ColumnDefinition
    {
        return $this->mediumInteger($name)->unsigned()->autoIncrement()->primary();
    }

    /** @throws SchemaException */
    public function mediumInteger(string $name): ColumnDefinition
    {
        return $this->addColumn('mediumInteger', $name);
    }

    /** @throws SchemaException */
    public function mediumText(string $name): ColumnDefinition
    {
        return $this->addColumn('mediumText', $name);
    }

    /**
     * @param string|list<string> $columns
     * @throws SchemaException
     */
    public function primary(string|array $columns, ?string $name = null): void
    {
        $this->addIndex('primary', $columns, $name);
    }

    /** @throws SchemaException */
    public function rememberToken(): ColumnDefinition
    {
        return $this->string('remember_token', 100)->nullable();
    }

    /** @throws SchemaException */
    public function renameColumn(string $from, string $to): void
    {
        self::assertUnqualifiedIdentifier($from);
        self::assertUnqualifiedIdentifier($to);
        $this->commands[] = ['type' => 'renameColumn', 'from' => $from, 'to' => $to];
    }

    /** @throws SchemaException */
    public function renameIndex(string $from, string $to): void
    {
        self::assertIdentifier($from);
        self::assertUnqualifiedIdentifier($to);
        $this->commands[] = ['type' => 'renameIndex', 'from' => $from, 'to' => $to];
    }

    /**
     * @param list<string> $allowed
     * @throws SchemaException
     */
    public function set(string $name, array $allowed): ColumnDefinition
    {
        return $this->addChoiceColumn('set', $name, $allowed);
    }

    /** @throws SchemaException */
    public function setNotNull(string $column): void
    {
        $this->alterNullability($column, false);
    }

    /** @throws SchemaException */
    public function smallIncrements(string $name = 'id'): ColumnDefinition
    {
        return $this->smallInteger($name)->unsigned()->autoIncrement()->primary();
    }

    /** @throws SchemaException */
    public function smallInteger(string $name): ColumnDefinition
    {
        return $this->addColumn('smallInteger', $name);
    }

    /** @throws SchemaException */
    public function softDeletes(string $name = 'deleted_at', int $precision = 0): ColumnDefinition
    {
        return $this->timestamp($name, $precision)->nullable();
    }

    /** @throws SchemaException */
    public function softDeletesTz(string $name = 'deleted_at', int $precision = 0): ColumnDefinition
    {
        return $this->timestampTz($name, $precision)->nullable();
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function string(string $name, int $length = 255): ColumnDefinition
    {
        if ($length < 1) {
            throw SchemaException::invalid('String length must be positive.');
        }

        return $this->addColumn('string', $name, $length);
    }

    /** @throws SchemaException */
    public function text(string $name): ColumnDefinition
    {
        return $this->addColumn('text', $name);
    }

    /** @throws SchemaException */
    public function time(string $name, int $precision = 0): ColumnDefinition
    {
        $this->assertTemporalPrecision($precision);

        return $this->addColumn('time', $name, precision: $precision);
    }

    /** @throws SchemaException */
    public function timestamp(string $name, int $precision = 0): ColumnDefinition
    {
        $this->assertTemporalPrecision($precision);

        return $this->addColumn('timestamp', $name, precision: $precision);
    }

    /** @throws SchemaException */
    public function timestamps(int $precision = 0): void
    {
        $this->timestamp('created_at', $precision)->nullable();
        $this->timestamp('updated_at', $precision)->nullable();
    }

    /** @throws SchemaException */
    public function timestampsTz(int $precision = 0): void
    {
        $this->timestampTz('created_at', $precision)->nullable();
        $this->timestampTz('updated_at', $precision)->nullable();
    }

    /** @throws SchemaException */
    public function timestampTz(string $name, int $precision = 0): ColumnDefinition
    {
        $this->assertTemporalPrecision($precision);

        return $this->addColumn('timestampTz', $name, precision: $precision);
    }

    /** @throws SchemaException */
    public function timeTz(string $name, int $precision = 0): ColumnDefinition
    {
        $this->assertTemporalPrecision($precision);

        return $this->addColumn('timeTz', $name, precision: $precision);
    }

    /** @throws SchemaException */
    public function tinyIncrements(string $name = 'id'): ColumnDefinition
    {
        return $this->tinyInteger($name)->unsigned()->autoIncrement()->primary();
    }

    /** @throws SchemaException */
    public function tinyInteger(string $name): ColumnDefinition
    {
        return $this->addColumn('tinyInteger', $name);
    }

    /** @throws SchemaException */
    public function tinyText(string $name): ColumnDefinition
    {
        return $this->addColumn('tinyText', $name);
    }

    /** @throws SchemaException */
    public function ulid(string $name): ColumnDefinition
    {
        return $this->addColumn('ulid', $name);
    }

    /**
     * @param string|list<string> $columns
     * @throws SchemaException
     */
    public function unique(string|array $columns, ?string $name = null): void
    {
        $this->addIndex('unique', $columns, $name);
    }

    /** @throws SchemaException */
    public function unsignedBigInteger(string $name): ColumnDefinition
    {
        return $this->bigInteger($name)->unsigned();
    }

    /** @throws SchemaException */
    public function unsignedInteger(string $name): ColumnDefinition
    {
        return $this->integer($name)->unsigned();
    }

    /** @throws SchemaException */
    public function unsignedMediumInteger(string $name): ColumnDefinition
    {
        return $this->mediumInteger($name)->unsigned();
    }

    /** @throws SchemaException */
    public function unsignedSmallInteger(string $name): ColumnDefinition
    {
        return $this->smallInteger($name)->unsigned();
    }

    /** @throws SchemaException */
    public function unsignedTinyInteger(string $name): ColumnDefinition
    {
        return $this->tinyInteger($name)->unsigned();
    }

    /** @throws SchemaException */
    public function uuid(string $name): ColumnDefinition
    {
        return $this->addColumn('uuid', $name);
    }

    /** @throws SchemaException */
    public function vector(string $name, int $dimensions): ColumnDefinition
    {
        $this->assertPositive($dimensions, 'Vector dimensions');

        return $this->addColumn('vector', $name, dimensions: $dimensions);
    }

    /** @throws SchemaException */
    public function year(string $name): ColumnDefinition
    {
        return $this->addColumn('year', $name);
    }

    /**
     * @param list<string> $allowed
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function addChoiceColumn(string $type, string $name, array $allowed): ColumnDefinition
    {
        if ($allowed === []) {
            throw SchemaException::invalid(sprintf('%s columns require at least one allowed value.', ucfirst($type)));
        }

        foreach ($allowed as $value) {
            if ($value === '') {
                throw SchemaException::invalid(sprintf('%s values cannot be empty.', ucfirst($type)));
            }
        }

        if (count(array_unique($allowed)) !== count($allowed)) {
            throw SchemaException::invalid(sprintf('%s values must be unique.', ucfirst($type)));
        }

        return $this->addColumn($type, $name, allowedValues: $allowed);
    }

    /**
     * @param list<string> $allowedValues
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function addColumn(
        string $type,
        string $name,
        ?int $length = null,
        ?int $precision = null,
        ?int $scale = null,
        array $allowedValues = [],
        ?string $spatialSubtype = null,
        ?int $srid = null,
        ?int $dimensions = null,
    ): ColumnDefinition {
        self::assertUnqualifiedIdentifier($name);

        foreach ($this->columns as $column) {
            if ($column->name === $name) {
                throw SchemaException::invalid(sprintf('Column "%s" is already defined.', $name));
            }
        }

        $column = new ColumnDefinition(
            $name,
            $type,
            $length,
            $precision,
            $scale,
            $allowedValues,
            $spatialSubtype,
            $srid,
            $dimensions,
        );
        $this->columns[] = $column;

        return $column;
    }

    /**
     * @param string|list<string> $columns
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function addIndex(string $type, string|array $columns, ?string $name): void
    {
        $resolved = is_array($columns) ? $columns : [$columns];
        $this->assertIdentifiers($resolved);

        if ($resolved === []) {
            throw SchemaException::invalid('An index requires at least one column.');
        }

        if ($name !== null) {
            self::assertIdentifier($name);
        }

        $this->indexes[] = ['type' => $type, 'columns' => $resolved, 'name' => $name];
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function addSpatialColumn(string $type, string $name, string $subtype, int $srid): ColumnDefinition
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9]*$/D', $subtype) !== 1) {
            throw SchemaException::invalid(sprintf('Invalid spatial subtype "%s".', $subtype));
        }

        if ($srid < 0) {
            throw SchemaException::invalid('A spatial reference identifier cannot be negative.');
        }

        return $this->addColumn(
            $type,
            $name,
            spatialSubtype: strtolower($subtype),
            srid: $srid,
        );
    }

    /** @throws SchemaException */
    private function alterNullability(string $column, bool $nullable): void
    {
        self::assertUnqualifiedIdentifier($column);
        if ($this->creating) {
            throw SchemaException::invalid('Cannot alter nullability while creating a table; define the column modifier instead.');
        }
        $this->commands[] = ['type' => $nullable ? 'dropNotNull' : 'setNotNull', 'name' => $column];
    }

    /**
     * @param list<string> $identifiers
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function assertIdentifiers(array $identifiers): void
    {
        foreach ($identifiers as $identifier) {
            self::assertUnqualifiedIdentifier($identifier);
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function assertPositive(int $value, string $description): void
    {
        if ($value < 1) {
            throw SchemaException::invalid($description . ' must be positive.');
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private function assertTemporalPrecision(int $precision): void
    {
        if ($precision < 0 || $precision > 6) {
            throw SchemaException::invalid('Temporal precision must be between zero and six.');
        }
    }
}
