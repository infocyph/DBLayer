<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\Lock\FileLockProvider;
use Infocyph\CacheLayer\Cache\Lock\LockHandle;
use Infocyph\CacheLayer\Cache\Lock\LockProviderInterface;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Events\DatabaseEvents\QueryExecuting;
use Infocyph\DBLayer\Events\Events;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Exceptions\MigrationException;
use Infocyph\DBLayer\Exceptions\QueryException;
use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Migration\Migration;
use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Migration\MigrationRunner;
use Infocyph\DBLayer\Migration\SeedRunner;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\CheckPredicate;
use Infocyph\DBLayer\Schema\SchemaGrammar;
use Infocyph\DBLayer\Schema\SchemaManager;

/** @throws RuntimeException */
function schemaNativeScalar(PDO $pdo, string $sql): string|int
{
    $statement = $pdo->query($sql);
    if ($statement === false) {
        throw new RuntimeException('Native test query failed.');
    }

    try {
        $value = $statement->fetchColumn();
        if (!is_string($value) && !is_int($value)) {
            throw new RuntimeException('Native test query returned an unexpected scalar.');
        }

        return $value;
    } finally {
        $statement->closeCursor();
    }
}

function schemaExpectConstraintDdlFailure(Closure $operation, string $driver, bool $notNull = false): void
{
    try {
        $operation();
    } catch (ConnectionException $failure) {
        if ($driver === 'pgsql') {
            expect($failure->nativeSqlState())->toBe($notNull ? '23502' : '23514');
        } else {
            $code = $failure->nativeDriverCode();
            expect($code)->not->toBeNull();
            expect(match ($driver) {
                'sqlite' => in_array($code, [19, 275, 1299], true),
                'mysql' => $code === 3819,
                'mariadb' => $code === 4025,
                'mssql' => $code === 547,
                default => false,
            })->toBeTrue();
        }

        return;
    }
    \PHPUnit\Framework\Assert::fail('Expected a native constraint violation during DDL.');
}

function schemaTestMigration(
    string $id,
    Closure $up,
    Closure $down,
): Migration {
    return new class($id, $up, $down) implements Migration {
        public function __construct(
            private readonly string $migrationId,
            private readonly Closure $apply,
            private readonly Closure $revert,
        ) {}

        #[\Override]
        public function id(): string
        {
            return $this->migrationId;
        }

        #[\Override]
        public function up(SchemaManager $schema, MigrationContext $context): void
        {
            ($this->apply)($schema, $context);
        }

        #[\Override]
        public function down(SchemaManager $schema, MigrationContext $context): void
        {
            ($this->revert)($schema, $context);
        }
    };
}

/**
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \InvalidArgumentException
 */
function schemaTestConnection(): Connection
{
    DB::purge();
    DB::addConnection(['driver' => 'sqlite', 'database' => ':memory:']);

    return DB::connection();
}

it('runs the schema migration lifecycle on every available driver', function (string $driver): void {
    DB::addConnection(dblayerRequireDriver($driver), 'schema_matrix');
    $connection = DB::connection('schema_matrix');
    $table = dblayerTable('schema_matrix_' . $driver);
    $ledger = dblayerTable('migration_ledger_' . $driver);
    $schema = new SchemaManager($connection);
    $migration = schemaTestMigration(
        '20260729000000_' . $table,
        static fn(SchemaManager $schema) => $schema->create(
            $table,
            static function (Blueprint $blueprint): void {
                $blueprint->id();
                $blueprint->string('name')->index();
            },
        ),
        static fn(SchemaManager $schema) => $schema->dropIfExists($table),
    );
    $runner = new MigrationRunner($connection, [$migration], table: $ledger);

    try {
        expect($runner->run())->toBe([$migration->id()])
            ->and($schema->hasTable($table))->toBeTrue()
            ->and($schema->hasColumn($table, 'name'))->toBeTrue()
            ->and($runner->status()[0]['applied'])->toBeTrue()
            ->and($runner->rollback())->toBe([$migration->id()])
            ->and($schema->hasTable($table))->toBeFalse();
    } finally {
        $schema->dropIfExists($table);
        $schema->dropIfExists($ledger);
    }
})->with('dblayer_drivers');

it('creates alters inspects renames and drops sqlite schemas', function (): void {
    $schema = new SchemaManager(schemaTestConnection());

    $schema->create('accounts', static function (Blueprint $table): void {
        $table->id();
        $table->string('email')->unique();
        $table->boolean('active')->default(true);
        $table->timestamp('created_at')->useCurrent();
    });

    expect($schema->hasTable('accounts'))->toBeTrue()
        ->and($schema->hasColumn('accounts', 'email'))->toBeTrue();

    $schema->table('accounts', static function (Blueprint $table): void {
        $table->string('display_name')->nullable();
        $table->renameColumn('active', 'enabled');
        $table->index('display_name');
    });

    expect($schema->hasColumn('accounts', 'display_name'))->toBeTrue()
        ->and($schema->hasColumn('accounts', 'enabled'))->toBeTrue();

    $schema->rename('accounts', 'users');
    expect($schema->hasTable('users'))->toBeTrue();

    $schema->dropIfExists('users');
    expect($schema->hasTable('users'))->toBeFalse();
});

it('distinguishes tables from views when inspecting native schema existence', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'table_identity');
    $connection = DB::connection('table_identity');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('table_identity');
    $view = dblayerTable('view_identity');
    $pdo = $connection->getPdo();

    $schema->create($name, static fn(Blueprint $table) => $table->integer('id'));
    try {
        $pdo->exec('CREATE VIEW ' . $view . ' AS SELECT id FROM ' . $name);
        try {
            expect($schema->hasTable($name))->toBeTrue()
                ->and($schema->hasColumn($name, 'id'))->toBeTrue()
                ->and($schema->hasTable($view))->toBeFalse()
                ->and($schema->hasColumn($view, 'id'))->toBeFalse();
        } finally {
            $pdo->exec('DROP VIEW ' . $view);
        }
    } finally {
        $schema->dropIfExists($name);
    }
})->with('dblayer_drivers');

it('resolves SQLite column descriptors in native namespace search order', function (): void {
    $connection = schemaTestConnection();
    $pdo = $connection->getPdo();
    $pdo->exec("ATTACH DATABASE ':memory:' AS aux");
    $pdo->exec('CREATE TABLE aux.items (aux_id INTEGER)');
    $schema = new SchemaManager($connection);

    expect($schema->hasTable('items'))->toBeTrue()
        ->and($schema->inspectColumns('items')[0]['namespace'])->toBe('aux')
        ->and($schema->hasColumn('items', 'aux_id'))->toBeTrue();
    $pdo->exec('CREATE TABLE main.items (main_id INTEGER)');
    expect($schema->inspectColumns('items')[0]['name'])->toBe('main_id');
    $pdo->exec('CREATE TEMP TABLE items (temp_id INTEGER)');
    expect($schema->inspectColumns('items')[0]['name'])->toBe('temp_id')
        ->and($schema->inspectColumns('main.items')[0]['name'])->toBe('main_id')
        ->and($schema->inspectColumns('aux.items')[0]['name'])->toBe('aux_id')
        ->and($schema->hasColumn('items', 'temp_id'))->toBeTrue()
        ->and($schema->hasColumn('items', 'main_id'))->toBeFalse();
    $pdo->exec('DROP TABLE temp.items');
    $pdo->exec('CREATE TEMP VIEW items AS SELECT 1 AS view_id');
    expect($schema->hasTable('items'))->toBeFalse()
        ->and(fn(): array => $schema->inspectColumns('items'))->toThrow(SchemaException::class)
        ->and($schema->hasTable('main.items'))->toBeTrue();
});

it('isolates SQLite indexes and table renames across attached schemas', function (): void {
    $connection = schemaTestConnection();
    $connection->getPdo()->exec("ATTACH DATABASE ':memory:' AS aux");
    $schema = new SchemaManager($connection);

    foreach (['main.items', 'aux.items'] as $name) {
        $schema->create($name, static function (Blueprint $table): void {
            $table->integer('id');
            $table->unique('id', 'items_id_unique');
        });
    }

    $schema->table('aux.items', static fn(Blueprint $table) => $table->dropUnique('items_id_unique'));
    expect($connection->select("SELECT name FROM main.sqlite_master WHERE type = 'index' AND name = 'items_id_unique'"))->toHaveCount(1)
        ->and($connection->select("SELECT name FROM aux.sqlite_master WHERE type = 'index' AND name = 'items_id_unique'"))->toBe([]);

    $schema->rename('aux.items', 'aux.renamed');
    expect($schema->hasTable('main.items'))->toBeTrue()
        ->and($schema->hasTable('aux.items'))->toBeFalse()
        ->and($schema->hasTable('aux.renamed'))->toBeTrue();
});

it('scopes native index changes to the requested table', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'index_owner');
    $schema = new SchemaManager(DB::connection('index_owner'));
    $selected = dblayerTable('index_selected');
    $owner = dblayerTable('index_owner');
    $index = $owner . '_lookup';
    $renamed = $owner . '_renamed';
    $schema->create($selected, static fn(Blueprint $table) => $table->integer('id'));
    try {
        $schema->create($owner, static function (Blueprint $table) use ($index): void {
            $table->integer('id');
            $table->unique('id', $index);
        });
        expect(fn() => $schema->table($selected, static function (Blueprint $table) use ($index): void {
            $table->integer('other');
            $table->dropUnique($index);
        }))->toThrow(SchemaException::class, 'Index does not belong')
            ->and($schema->hasColumn($selected, 'other'))->toBeFalse();

        if ($driver === 'pgsql') {
            expect(fn() => $schema->table($selected, static fn(Blueprint $table) => $table->renameIndex($index, $renamed)))
                ->toThrow(SchemaException::class, 'Index does not belong');
        }

        expect($schema->compareIndexColumns($owner, $index, ['id'], unique: true))->toBe([]);
        $schema->table($owner, static fn(Blueprint $table) => $table->dropUnique($index));
        expect($schema->inspectIndexColumns($owner))->toBe([]);
    } finally {
        $schema->dropIfExists($owner);
        $schema->dropIfExists($selected);
    }
})->with(['sqlite', 'pgsql']);

it('preserves a round-trip floating point CHECK threshold in SQLite', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $schema->create('rates', static function (Blueprint $table): void {
        $table->float('amount');
        $table->check('minimum_amount', CheckPredicate::compare('amount', '>=', 1.000000000000001));
    });

    $pdo = $connection->getPdo();
    expect(fn() => $pdo->exec('INSERT INTO rates VALUES (1)'))->toThrow(PDOException::class, 'CHECK constraint failed');
    $pdo->exec('INSERT INTO rates VALUES (1.000000000000001)');
    expect($connection->table('rates')->count())->toBe(1);
});

it('compiles driver-specific column types and rejects unsafe ddl', function (string $driver): void {
    $grammar = new SchemaGrammar($driver);
    $blueprint = new Blueprint('events', true);
    $blueprint->id();
    $blueprint->uuid('public_id')->unique();
    $blueprint->json('payload');
    $blueprint->decimal('amount', 12, 4)->default(0);
    $blueprint->timestamp('created_at')->useCurrent();

    $sql = $grammar->compile($blueprint);

    expect($sql)->not->toBeEmpty()
        ->and(implode(' ', $sql))->toContain('CREATE TABLE');

    if ($driver === 'pgsql') {
        expect($sql[0])->toContain('BIGSERIAL')->toContain('"payload" JSON');
    } elseif ($driver === 'mysql') {
        expect($sql[0])->toContain('AUTO_INCREMENT')->toContain('JSON');
    } else {
        expect($sql[0])->toContain('AUTOINCREMENT')->toContain('"payload" TEXT');
    }
})->with(['mysql', 'pgsql', 'sqlite']);

it('fails explicitly for sqlite foreign-key alteration', function (): void {
    $blueprint = new Blueprint('children');
    $blueprint->foreign('parent_id')->references('id')->on('parents');

    expect(fn(): array => (new SchemaGrammar('sqlite'))->compile($blueprint))
        ->toThrow(SchemaException::class, 'add foreign key');
});

it('runs ordered migrations reports status and rolls back by batch', function (): void {
    $connection = schemaTestConnection();
    $first = schemaTestMigration(
        '20260101000000_create_users',
        static fn(SchemaManager $schema) => $schema->create(
            'users',
            static function (Blueprint $table): void {
                $table->id();
                $table->string('name');
            },
        ),
        static fn(SchemaManager $schema) => $schema->dropIfExists('users'),
    );
    $second = schemaTestMigration(
        '20260101000001_add_email',
        static fn(SchemaManager $schema) => $schema->table(
            'users',
            static fn(Blueprint $table) => $table->string('email')->nullable(),
        ),
        static fn(SchemaManager $schema) => $schema->table(
            'users',
            static fn(Blueprint $table) => $table->dropColumn('email'),
        ),
    );
    $lockDirectory = sys_get_temp_dir() . '/dblayer-migration-locks-' . bin2hex(random_bytes(4));
    $runner = new MigrationRunner(
        $connection,
        [$second, $first],
        new FileLockProvider($lockDirectory),
    );

    expect($runner->run())->toBe([$first->id(), $second->id()])
        ->and($runner->run())->toBe([])
        ->and($runner->status())->toBe([
            ['id' => $first->id(), 'applied' => true, 'batch' => 1],
            ['id' => $second->id(), 'applied' => true, 'batch' => 1],
        ])
        ->and($runner->rollback())->toBe([$second->id(), $first->id()])
        ->and((new SchemaManager($connection))->hasTable('users'))->toBeFalse();
});

it('rolls back failed transactional ddl without writing the ledger', function (): void {
    $connection = schemaTestConnection();
    $migration = schemaTestMigration(
        '20260101000000_fail_atomically',
        static function (SchemaManager $schema): void {
            $schema->create('temporary_data', static fn(Blueprint $table) => $table->id());
            throw new RuntimeException('expected failure');
        },
        static fn() => null,
    );
    $runner = new MigrationRunner($connection, [$migration]);

    expect(fn(): array => $runner->run())
        ->toThrow(MigrationException::class, 'expected failure')
        ->and((new SchemaManager($connection))->hasTable('temporary_data'))->toBeFalse()
        ->and($runner->status()[0]['applied'])->toBeFalse();
});

it('requires authorization for destructive migration operations', function (): void {
    $runner = new MigrationRunner(schemaTestConnection(), []);

    expect(fn(): array => $runner->reset())
        ->toThrow(MigrationException::class, 'explicit authorization')
        ->and(fn(): array => $runner->fresh())
        ->toThrow(MigrationException::class, 'explicit authorization');
});

it('resets and freshly rebuilds an explicitly authorized schema', function (): void {
    $connection = schemaTestConnection();
    $migration = schemaTestMigration(
        '20260101000000_create_records',
        static fn(SchemaManager $schema) => $schema->create(
            'records',
            static fn(Blueprint $table) => $table->id(),
        ),
        static fn(SchemaManager $schema) => $schema->dropIfExists('records'),
    );
    $runner = new MigrationRunner($connection, [$migration]);
    $schema = new SchemaManager($connection);

    expect($runner->run())->toBe([$migration->id()])
        ->and($runner->reset(true))->toBe([$migration->id()])
        ->and($schema->hasTable('records'))->toBeFalse()
        ->and($runner->fresh(true))->toBe([$migration->id()])
        ->and($schema->hasTable('records'))->toBeTrue()
        ->and($runner->status()[0]['applied'])->toBeTrue();
});

it('previews pending sql without applying it', function (): void {
    $connection = schemaTestConnection();
    $migration = schemaTestMigration(
        '20260101000000_preview',
        static fn(SchemaManager $schema) => $schema->create(
            'previewed',
            static fn(Blueprint $table) => $table->id(),
        ),
        static fn(SchemaManager $schema) => $schema->dropIfExists('previewed'),
    );
    $runner = new MigrationRunner($connection, [$migration]);

    $preview = $runner->pretend();

    expect($preview[$migration->id()][0]['sql'])->toContain('CREATE TABLE')
        ->and((new SchemaManager($connection))->hasTable('previewed'))->toBeFalse()
        ->and((new SchemaManager($connection))->hasTable('migrations'))->toBeFalse();
});

it('honors connection table prefixes throughout schema and ledger operations', function (): void {
    DB::purge();
    DB::addConnection([
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => 'app_',
    ]);
    $schema = DB::schema();
    $schema->create('groups', static fn(Blueprint $table) => $table->id());
    $schema->create('items', static function (Blueprint $table): void {
        $table->id();
        $table->bigInteger('group_id')->unsigned();
        $table->string('name');
    });

    expect($schema->hasTable('items'))->toBeTrue()
        ->and($schema->tables())->toContain('app_items')
        ->and(DB::table('groups')->insert(['id' => 10]))->toBeTrue()
        ->and(DB::table('items')->insert(['id' => 1, 'group_id' => 10, 'name' => 'before']))->toBeTrue()
        ->and(DB::table('items')->where('id', 1)->value('name'))->toBe('before')
        ->and(DB::table('items')->where('id', 1)->update(['name' => 'after']))->toBe(1)
        ->and(DB::table('items')->select('items.name')->first()['name'] ?? null)->toBe('after')
        ->and(
            DB::table('items')
                ->join('groups', 'items.group_id', '=', 'groups.id')
                ->where('items.id', 1)
                ->count(),
        )->toBe(1)
        ->and(DB::table('items')->where('id', 1)->delete())->toBe(1)
        ->and(DB::table('items')->count())->toBe(0);

    $schema->drop('items');
    expect($schema->hasTable('items'))->toBeFalse();
});

it('refuses concurrent migration ownership', function (): void {
    $connection = schemaTestConnection();
    $directory = sys_get_temp_dir() . '/dblayer-migration-locks-' . bin2hex(random_bytes(4));
    $provider = new FileLockProvider($directory);
    $part = static function (string $key) use ($connection): string {
        $value = $connection->getConfig()->get($key, '');
        \PHPUnit\Framework\Assert::assertIsScalar($value);

        return (string) $value;
    };
    $identity = implode("\0", [
        $connection->getDriverName(),
        $part('host'),
        $part('unix_socket'),
        $part('port'),
        $connection->getDatabaseName(),
        $part('schema'),
        'migrations',
    ]);
    $key = 'dblayer:migrations:' . hash('sha256', $identity);
    $handle = $provider->acquire($key, 0.0, 30.0);
    $runner = new MigrationRunner(
        $connection,
        [],
        $provider,
        lockWaitSeconds: 0.0,
    );

    try {
        expect(fn(): array => $runner->run())
            ->toThrow(MigrationException::class, 'Unable to acquire');
    } finally {
        $provider->release($handle);
    }
});

it('stops a migration when its distributed lease is lost', function (): void {
    $connection = schemaTestConnection();
    $provider = new class implements LockProviderInterface {
        #[\Override]
        public function acquire(string $key, float $waitSeconds, float $leaseSeconds = 30.0): LockHandle
        {
            return new LockHandle($key, (string) $waitSeconds, leaseSeconds: $leaseSeconds);
        }

        #[\Override]
        public function refresh(?LockHandle $handle, float $leaseSeconds): bool
        {
            return $handle === null && $leaseSeconds > 0.0;
        }

        #[\Override]
        public function release(?LockHandle $handle): void
        {
            if ($handle === null) {
                return;
            }
        }
    };
    $migration = schemaTestMigration(
        '20260101000000_never_applied',
        static fn(SchemaManager $schema) => $schema->create(
            'lease_lost',
            static fn(Blueprint $table) => $table->id(),
        ),
        static fn() => null,
    );
    $runner = new MigrationRunner($connection, [$migration], $provider);

    expect(fn(): array => $runner->run())
        ->toThrow(MigrationException::class, 'lease')
        ->and((new SchemaManager($connection))->hasTable('lease_lost'))->toBeFalse();
});

it('executes explicit seeders transactionally', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $schema->create('labels', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    $count = (new SeedRunner($connection))->run([
        static fn(Connection $db) => $db->table('labels')->insert(['name' => 'first']),
        static fn(Connection $db) => $db->table('labels')->insert(['name' => 'second']),
    ]);

    expect($count)->toBe(2)
        ->and($connection->table('labels')->count())->toBe(2);
});

it('rolls back all seed writes when a transactional seeder fails', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $schema->create('labels', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    expect(fn(): int => (new SeedRunner($connection))->run([
        static fn(Connection $db) => $db->table('labels')->insert(['name' => 'discarded']),
        static fn() => throw new RuntimeException('seed failure'),
    ]))->toThrow(RuntimeException::class, 'seed failure')
        ->and($connection->table('labels')->count())->toBe(0);
});

it('creates and enforces the extended portable schema catalog on sqlite', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);

    $schema->create('extended_catalog', static function (Blueprint $table): void {
        $table->id();
        $table->char('country', 2);
        $table->tinyInteger('tiny_value');
        $table->mediumInteger('medium_value');
        $table->tinyText('tiny_text');
        $table->mediumText('medium_text');
        $table->longText('long_text');
        $table->double('double_value');
        $table->time('time_value', 3);
        $table->timeTz('time_tz_value', 3);
        $table->dateTimeTz('datetime_tz_value', 3);
        $table->timestampTz('timestamp_tz_value', 3);
        $table->year('year_value');
        $table->jsonb('jsonb_value');
        $table->enum('state', ['new', 'ready']);
        $table->ipAddress('ip_value');
        $table->macAddress('mac_value');
        $table->ulid('ulid_value');
        $table->integer('price');
        $table->integer('quantity');
        $table->integer('total')->storedAs('price * quantity');
        $table->integer('total_virtual')->virtualAs('price * quantity');
    });

    expect($connection->table('extended_catalog')->insert([
        'country' => 'BD',
        'tiny_value' => 1,
        'medium_value' => 2,
        'tiny_text' => 'tiny',
        'medium_text' => 'medium',
        'long_text' => 'long',
        'double_value' => 12.5,
        'time_value' => '08:00:00.000',
        'time_tz_value' => '08:00:00+06:00',
        'datetime_tz_value' => '2026-07-29 08:00:00+06:00',
        'timestamp_tz_value' => '2026-07-29 08:00:00+06:00',
        'year_value' => 2026,
        'jsonb_value' => '{"ready":true}',
        'state' => 'ready',
        'ip_value' => '127.0.0.1',
        'mac_value' => '00:11:22:33:44:55',
        'ulid_value' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
        'price' => 7,
        'quantity' => 6,
    ]))->toBeTrue()
        ->and($connection->table('extended_catalog')->value('total'))->toBe(42)
        ->and($connection->table('extended_catalog')->value('total_virtual'))->toBe(42);

    expect(fn(): bool => $connection->table('extended_catalog')->insert([
        'country' => 'BD',
        'tiny_value' => 1,
        'medium_value' => 2,
        'tiny_text' => 'tiny',
        'medium_text' => 'medium',
        'long_text' => 'long',
        'double_value' => 12.5,
        'time_value' => '08:00:00',
        'time_tz_value' => '08:00:00',
        'datetime_tz_value' => '2026-07-29 08:00:00',
        'timestamp_tz_value' => '2026-07-29 08:00:00',
        'year_value' => 2026,
        'jsonb_value' => '{}',
        'state' => 'invalid',
        'ip_value' => '127.0.0.1',
        'mac_value' => '00:11:22:33:44:55',
        'ulid_value' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
        'price' => 1,
        'quantity' => 1,
    ]))->toThrow(QueryException::class);
});

/**
 * @return resource
 * @throws RuntimeException
 */
function schemaBinaryStream(string $bytes)
{
    $stream = fopen('php://memory', 'w+b');
    if ($stream === false) {
        throw new RuntimeException('Cannot open binary test stream.');
    }
    if (fwrite($stream, $bytes) !== strlen($bytes) || !rewind($stream)) {
        fclose($stream);
        throw new RuntimeException('Cannot prepare binary test stream.');
    }

    return $stream;
}

it('preserves byte distinctions using length-qualified bounded binary keys and native LOB bindings', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'binary_matrix');
    $connection = DB::connection('binary_matrix');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('binary_keys');
    $values = ["A", "a", "A ", "A\0", "\xFF\x00"];

    try {
        $schema->create($name, static function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->binary('key_bytes', 16);
            $table->integer('key_length');
            $table->check('key_length_valid', CheckPredicate::byteLengthEquals('key_bytes', 'key_length'));
            $table->unique(['key_length', 'key_bytes']);
        });
        foreach ($values as $index => $bytes) {
            $stream = schemaBinaryStream($bytes);
            try {
                expect($connection->table($name)->insert(['id' => $index + 1, 'key_bytes' => $stream, 'key_length' => strlen($bytes)]))->toBeTrue();
            } finally {
                fclose($stream);
            }
        }
        foreach ($values as $bytes) {
            $stream = schemaBinaryStream($bytes);
            try {
                expect($connection->table($name)->where('key_length', strlen($bytes))->where('key_bytes', $stream)->count())->toBe(1);
            } finally {
                fclose($stream);
            }
        }
        $duplicate = schemaBinaryStream($values[0]);
        try {
            expect(fn(): bool => $connection->table($name)->insert(['id' => 99, 'key_bytes' => $duplicate, 'key_length' => strlen($values[0])]))
                ->toThrow(QueryException::class);
        } finally {
            fclose($duplicate);
        }
        $invalid = schemaBinaryStream('A');
        try {
            expect(fn(): bool => $connection->table($name)->insert(['id' => 100, 'key_bytes' => $invalid, 'key_length' => 3]))
                ->toThrow(QueryException::class);
        } finally {
            fclose($invalid);
        }
        expect($connection->table($name)->count())->toBe(count($values));
    } finally {
        $schema->dropIfExists($name);
    }
})->with('dblayer_drivers');

it('verifies stored binary octets and rejects oversized length-qualified writes', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'binary_roundtrip');
    $connection = DB::connection('binary_roundtrip');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('binary_roundtrip');
    $constraint = dblayerTable('binary_length_valid');
    $bytes = "\xFF\x00A ";
    $hex = match ($driver) {
        'pgsql' => "encode(key_bytes, 'hex')",
        'mssql' => 'CONVERT(varchar(32), key_bytes, 2)',
        default => 'hex(key_bytes)',
    };

    try {
        $schema->create($name, static function (Blueprint $table) use ($constraint): void {
            $table->integer('id')->primary();
            $table->binary('key_bytes', 4);
            $table->integer('key_length');
            $table->check($constraint, CheckPredicate::byteLengthEquals('key_bytes', 'key_length'));
        });
        $valid = schemaBinaryStream($bytes);
        try {
            expect($connection->table($name)->insert(['id' => 1, 'key_bytes' => $valid, 'key_length' => strlen($bytes)]))->toBeTrue();
        } finally {
            fclose($valid);
        }
        $storedHex = $connection->scalar(sprintf('SELECT %s FROM %s WHERE id = ?', $hex, $name), [1]);
        \PHPUnit\Framework\Assert::assertIsString($storedHex);
        expect(strtolower($storedHex))->toBe(bin2hex($bytes));

        $oversized = schemaBinaryStream($bytes . 'X');
        try {
            expect(fn(): bool => $connection->table($name)->insert(['id' => 2, 'key_bytes' => $oversized, 'key_length' => 5]))
                ->toThrow(QueryException::class);
        } finally {
            fclose($oversized);
        }
        expect($connection->table($name)->count())->toBe(1);
    } finally {
        $schema->dropIfExists($name);
    }
})->with('dblayer_drivers');

it('enforces byte-exact length-qualified composite foreign keys', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'binary_foreign');
    $connection = DB::connection('binary_foreign');
    $schema = new SchemaManager($connection);
    $parent = dblayerTable('binary_parent');
    $child = dblayerTable('binary_child');
    $parentCheck = dblayerTable('parent_length_valid');
    $childCheck = dblayerTable('child_length_valid');

    try {
        $schema->create($parent, static function (Blueprint $table) use ($parentCheck): void {
            $table->binary('key_bytes', 16);
            $table->integer('key_length');
            $table->check($parentCheck, CheckPredicate::byteLengthEquals('key_bytes', 'key_length'));
            $table->primary(['key_length', 'key_bytes']);
        });
        $schema->create($child, static function (Blueprint $table) use ($parent, $childCheck): void {
            $table->integer('id')->primary();
            $table->binary('key_bytes', 16);
            $table->integer('key_length');
            $table->check($childCheck, CheckPredicate::byteLengthEquals('key_bytes', 'key_length'));
            $table->foreign(['key_length', 'key_bytes'])->references(['key_length', 'key_bytes'])->on($parent)->onDelete('cascade');
        });

        foreach (['A', "A\0"] as $index => $bytes) {
            $parentStream = schemaBinaryStream($bytes);
            $childStream = schemaBinaryStream($bytes);
            try {
                expect($connection->table($parent)->insert(['key_length' => strlen($bytes), 'key_bytes' => $parentStream]))->toBeTrue()
                    ->and($connection->table($child)->insert(['id' => $index + 1, 'key_length' => strlen($bytes), 'key_bytes' => $childStream]))->toBeTrue();
            } finally {
                fclose($parentStream);
                fclose($childStream);
            }
        }

        $orphan = schemaBinaryStream("A\0\0");
        try {
            expect(fn(): bool => $connection->table($child)->insert(['id' => 3, 'key_length' => 3, 'key_bytes' => $orphan]))
                ->toThrow(QueryException::class);
        } finally {
            fclose($orphan);
        }

        $deleted = schemaBinaryStream('A');
        try {
            expect($connection->table($parent)->where('key_length', 1)->where('key_bytes', $deleted)->delete())->toBe(1);
        } finally {
            fclose($deleted);
        }
        expect(array_map(dblayerTestInt(...), $connection->table($child)->pluck('id')))->toBe([2])
            ->and($connection->table($parent)->count())->toBe(1);
    } finally {
        $schema->dropIfExists($child);
        $schema->dropIfExists($parent);
    }
})->with('dblayer_drivers');

it('records SQL Server trailing zero equality for ordinary VARBINARY unique keys', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'binary_padding');
    $connection = DB::connection('binary_padding');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('binary_padding');

    try {
        $schema->create($name, static function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->binary('key_bytes', 16)->unique();
        });
        $first = schemaBinaryStream('A');
        try {
            expect($connection->table($name)->insert(['id' => 1, 'key_bytes' => $first]))->toBeTrue();
        } finally {
            fclose($first);
        }
        $second = schemaBinaryStream("A\0");
        try {
            expect(fn(): bool => $connection->table($name)->insert(['id' => 2, 'key_bytes' => $second]))
                ->toThrow(QueryException::class);
        } finally {
            fclose($second);
        }
        expect($connection->table($name)->count())->toBe(1);
    } finally {
        $schema->dropIfExists($name);
    }
})->with(static fn(): array => array_values(array_intersect(dblayerAvailableDrivers(), ['mssql'])));

it('resolves implicit SQLite foreign key targets only for matching primary key arity', function (): void {
    $connection = schemaTestConnection();
    $pdo = $connection->getPdo();
    $pdo->exec('CREATE TABLE implicit_parent (tenant_id INTEGER, item_id INTEGER, PRIMARY KEY (tenant_id, item_id))');
    $pdo->exec('CREATE TABLE implicit_child (tenant_id INTEGER, item_id INTEGER, FOREIGN KEY (tenant_id, item_id) REFERENCES implicit_parent)');
    $pdo->exec('CREATE TABLE invalid_child (item_id INTEGER REFERENCES implicit_parent)');
    $pdo->exec('CREATE TABLE missing_child (item_id INTEGER REFERENCES absent_parent)');
    $schema = new SchemaManager($connection);

    expect(array_column($schema->inspectForeignKeyColumns('implicit_child'), 'referencedColumn'))->toBe(['tenant_id', 'item_id'])
        ->and(array_column($schema->inspectForeignKeyColumns('invalid_child'), 'referencedColumn'))->toBe([null])
        ->and(array_column($schema->inspectForeignKeyColumns('missing_child'), 'referencedColumn'))->toBe([null])
        ->and($schema->compareForeignKeyColumns('implicit_child', [
            'columns' => ['tenant_id', 'item_id'],
            'referencedColumns' => ['tenant_id', 'item_id'],
            'referencedNamespace' => 'main',
            'referencedTable' => 'implicit_parent',
            'onUpdate' => 'NO ACTION',
            'onDelete' => 'NO ACTION',
        ]))->toBe([]);
});

it('rejects malformed ordered key expectations before comparing native descriptors', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $connection->statement('CREATE TABLE key_expectations (id INTEGER PRIMARY KEY, label TEXT)');
    $connection->statement('CREATE INDEX key_label ON key_expectations (label)');
    foreach ([[1], [null], [['id']], ['id', 'id'], ['key' => 'id']] as $expected) {
        expect(fn(): array => $schema->comparePrimaryKeyColumns('key_expectations', $expected))->toThrow(SchemaException::class)
            ->and(fn(): array => $schema->compareIndexColumns('key_expectations', 'key_label', $expected))->toThrow(SchemaException::class);
    }
    expect($schema->comparePrimaryKeyColumns('key_expectations', ['id']))->toBe([])
        ->and($schema->compareIndexColumns('key_expectations', 'key_label', ['label']))->toBe([]);
});

it('rejects malformed foreign key expectations with a schema exception', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $connection->statement('CREATE TABLE fk_expectation_parent (id INTEGER PRIMARY KEY)');
    $connection->statement('CREATE TABLE fk_expectation_child (parent_id INTEGER REFERENCES fk_expectation_parent(id))');
    $valid = [
        'columns' => ['parent_id'],
        'referencedColumns' => ['id'],
        'referencedNamespace' => 'main',
        'referencedTable' => 'fk_expectation_parent',
        'onUpdate' => 'NO ACTION',
        'onDelete' => 'NO ACTION',
    ];
    foreach ([[], array_replace($valid, ['columns' => 'parent_id']),
        array_replace($valid, ['referencedColumns' => [null]]),
        array_replace($valid, ['referencedTable' => 123]),
        $valid + ['enabled' => null], $valid + ['unknown' => true]] as $expected) {
        expect(fn(): array => $schema->compareForeignKeyColumns('fk_expectation_child', $expected))->toThrow(SchemaException::class);
    }
    expect($schema->compareForeignKeyColumns('fk_expectation_child', $valid))->toBe([]);
});

it('disambiguates structurally different SQLite foreign keys by explicit native name', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $connection->statement('CREATE TABLE fk_named_first (id INTEGER PRIMARY KEY)');
    $connection->statement('CREATE TABLE fk_named_second (id INTEGER PRIMARY KEY)');
    $connection->statement(<<<'SQL'
        CREATE TABLE fk_named_child (
            parent_id INTEGER,
            CONSTRAINT first_fk FOREIGN KEY (parent_id) REFERENCES fk_named_first(id),
            CONSTRAINT second_fk FOREIGN KEY (parent_id) REFERENCES fk_named_second(id)
        )
        SQL);
    $expected = [
        'columns' => ['parent_id'],
        'referencedColumns' => ['id'],
        'referencedNamespace' => 'main',
        'referencedTable' => 'fk_named_first',
        'onUpdate' => 'NO ACTION',
        'onDelete' => 'NO ACTION',
    ];
    expect(fn(): array => $schema->compareForeignKeyColumns('fk_named_child', $expected))->toThrow(SchemaException::class)
        ->and($schema->compareForeignKeyColumns('fk_named_child', $expected + ['name' => 'first_fk']))->toBe([])
        ->and(fn(): array => $schema->compareForeignKeyColumns('fk_named_child', $expected + ['name' => 'missing_fk']))->toThrow(SchemaException::class);
});

it('inspects SQLite rowid primary keys without inventing physical indexes', function (): void {
    $schema = new SchemaManager(schemaTestConnection());
    $schema->create('rowid_items', static fn(Blueprint $table) => $table->integer('id')->primary());
    $schema->create('no_primary', static fn(Blueprint $table) => $table->integer('id'));

    expect($schema->inspectPrimaryKeyColumns('rowid_items'))->toBe(['id'])
        ->and($schema->inspectIndexColumns('rowid_items'))->toBe([])
        ->and($schema->inspectPrimaryKeyColumns('no_primary'))->toBe([])
        ->and($schema->comparePrimaryKeyColumns('rowid_items', ['id']))->toBe([])
        ->and($schema->comparePrimaryKeyColumns('no_primary', []))->toBe([]);
});

it('enforces SQLite foreign keys by default on new and reconnected handles', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    expect($schema->inspectSessionIntegrity()['foreignKeyChecks'])->toBeTrue()
        ->and($schema->inspectSessionIntegrity()['checkConstraints'])->toBeTrue();

    $schema->create('integrity_parents', static fn(Blueprint $table) => $table->integer('id')->primary());
    $schema->create('integrity_children', static function (Blueprint $table): void {
        $table->integer('parent_id');
        $table->foreign('parent_id')->references('id')->on('integrity_parents');
    });
    expect(fn(): bool => $connection->table('integrity_children')->insert(['parent_id' => 1]))
        ->toThrow(QueryException::class);

    $connection->getPdo()->exec('PRAGMA foreign_keys = OFF');
    $connection->getPdo()->exec('PRAGMA ignore_check_constraints = ON');
    $connection->reconnect(true);
    expect($schema->inspectSessionIntegrity()['foreignKeyChecks'])->toBeTrue()
        ->and($schema->inspectSessionIntegrity()['checkConstraints'])->toBeTrue();
});

it('reports native session integrity controls without inferring unknown flags', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'session_integrity');
    $connection = DB::connection('session_integrity');
    $schema = new SchemaManager($connection);
    $state = $schema->inspectSessionIntegrity();

    expect(array_keys($state))->toBe(['foreignKeyChecks', 'checkConstraints', 'uniqueChecks', 'originTriggers']);
    if ($driver === 'sqlite') {
        $pdo = $connection->getPdo();
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec('PRAGMA ignore_check_constraints = ON');
        try {
            expect($schema->inspectSessionIntegrity())->toBe([
                'foreignKeyChecks' => false,
                'checkConstraints' => false,
                'uniqueChecks' => null,
                'originTriggers' => null,
            ]);
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA ignore_check_constraints = OFF');
            expect($schema->inspectSessionIntegrity()['foreignKeyChecks'])->toBeTrue()
                ->and($schema->inspectSessionIntegrity()['checkConstraints'])->toBeTrue();
        } finally {
            $pdo->exec('PRAGMA foreign_keys = ' . ($state['foreignKeyChecks'] === true ? 'ON' : 'OFF'));
            $pdo->exec('PRAGMA ignore_check_constraints = ' . ($state['checkConstraints'] === true ? 'OFF' : 'ON'));
        }
    } elseif ($driver === 'mysql' || $driver === 'mariadb') {
        expect($state['foreignKeyChecks'])->toBeTrue()
            ->and($state['uniqueChecks'])->toBeTrue()
            ->and($state['checkConstraints'])->toBe($driver === 'mariadb' ? true : null);
        $pdo = $connection->getPdo();
        $pdo->exec('SET SESSION foreign_key_checks = 0');
        try {
            expect($schema->inspectSessionIntegrity()['foreignKeyChecks'])->toBeFalse();
        } finally {
            $pdo->exec('SET SESSION foreign_key_checks = 1');
        }
    } elseif ($driver === 'pgsql') {
        expect($state['originTriggers'])->toBeTrue()
            ->and($state['foreignKeyChecks'])->toBeNull();
    } else {
        expect(array_values($state))->toBe([null, null, null, null]);
    }
})->with('dblayer_drivers');

it('inspects ordered physical composite index members across native catalogs', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'index_catalog');
    $connection = DB::connection('index_catalog');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('index_catalog');
    $index = dblayerTable('index_ordered');

    try {
        $schema->create($name, static function (Blueprint $table) use ($index): void {
            $table->integer('first_id');
            $table->integer('second_id');
            $table->string('label', 32);
            $table->primary(['first_id', 'second_id']);
            $table->unique(['label', 'second_id'], $index);
        });

        $members = $schema->inspectIndexColumns($name);
        $unique = array_values(array_filter($members, static fn(array $member): bool => $member['index'] === $index));
        $primary = array_values(array_filter($members, static fn(array $member): bool => $member['primary']));
        expect(array_column($unique, 'column'))->toBe(['label', 'second_id'])
            ->and(array_column($unique, 'ordinal'))->toBe([1, 2])
            ->and(array_column($unique, 'unique'))->toBe([true, true])
            ->and(array_column($unique, 'partial'))->toBe([false, false])
            ->and(array_column($primary, 'column'))->toBe(['first_id', 'second_id'])
            ->and($schema->inspectPrimaryKeyColumns($name))->toBe(['first_id', 'second_id'])
            ->and($schema->comparePrimaryKeyColumns($name, ['first_id', 'second_id']))->toBe([])
            ->and($schema->comparePrimaryKeyColumns($name, ['second_id', 'first_id']))->toBe([
                ['attribute' => 'primaryKeyColumns', 'expected' => ['second_id', 'first_id'], 'actual' => ['first_id', 'second_id']],
            ])
            ->and(fn(): array => $schema->comparePrimaryKeyColumns($name, ['first_id', 'first_id']))->toThrow(SchemaException::class)
            ->and(fn(): array => $schema->comparePrimaryKeyColumns($name, ['first' => 'first_id', 'second' => 'second_id']))->toThrow(SchemaException::class);
        expect($schema->compareIndexColumns($name, $index, ['label', 'second_id'], true))->toBe([])
            ->and($schema->compareIndexColumns($name, $index, ['second_id', 'label'], false))->toBe([
                ['attribute' => 'indexColumns', 'expected' => ['second_id', 'label'], 'actual' => ['label', 'second_id']],
                ['attribute' => 'unique', 'expected' => false, 'actual' => true],
            ])
            ->and($schema->compareIndexColumns($name, 'absent_index', ['label']))->toBe([
                ['attribute' => 'indexColumns', 'expected' => ['label'], 'actual' => null],
            ])
            ->and($schema->compareIndexColumns($name, $index, ['label', 'second_id'], true, true))->toBe(
                in_array($driver, ['pgsql', 'mssql'], true) ? [] : [
                    ['attribute' => 'usable', 'expected' => true, 'actual' => null],
                ],
            );
    } finally {
        $schema->dropIfExists($name);
    }
    expect(fn(): array => $schema->inspectIndexColumns($name))->toThrow(SchemaException::class);
})->with('dblayer_drivers');

it('reports deterministic column differences without treating unknown metadata as a match', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'column_comparison');
    $connection = DB::connection('column_comparison');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('column_comparison');

    try {
        $schema->create($name, static function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->string('label', 32)->nullable();
        });
        expect($schema->compareColumns($name, ['label' => ['declaredNotNull' => false]]))->toBe([]);
        $differences = $schema->compareColumns($name, [
            'missing_column' => ['ordinal' => 3],
            'label' => ['declaredNotNull' => true, 'characterMaximumLength' => 64],
        ]);
        expect($differences)->toBe([
            ['column' => 'label', 'attribute' => 'characterMaximumLength', 'reason' => $driver === 'sqlite' ? 'unknown' : 'mismatch', 'expected' => 64, 'actual' => $driver === 'sqlite' ? null : 32],
            ['column' => 'label', 'attribute' => 'declaredNotNull', 'reason' => 'mismatch', 'expected' => true, 'actual' => false],
            ['column' => 'missing_column', 'attribute' => 'ordinal', 'reason' => 'missing', 'expected' => 3, 'actual' => null],
        ])->and(fn(): array => $schema->compareColumns($name, ['label' => ['unsupported' => true]]))->toThrow(SchemaException::class);
    } finally {
        $schema->dropIfExists($name);
    }
    expect(fn(): array => $schema->compareColumns($name, ['label' => ['ordinal' => 2]]))->toThrow(SchemaException::class);
})->with('dblayer_drivers');

it('rejects malformed column comparison expectation containers', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $connection->statement('CREATE TABLE column_expectations (id INTEGER PRIMARY KEY)');
    foreach ([[], ['id' => null], ['id' => 'ordinal'], ['id' => []], [0 => ['ordinal' => 1]],
        ['id' => [0 => 1]], ['id' => ['ordinal' => '1']]] as $expected) {
        expect(fn(): array => $schema->compareColumns('column_expectations', $expected))->toThrow(SchemaException::class);
    }
    expect($schema->compareColumns('column_expectations', ['id' => ['ordinal' => 1]]))->toBe([]);
});

it('inspects authoritative native ordinary table column descriptors', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'column_catalog');
    $connection = DB::connection('column_catalog');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('column_catalog');

    try {
        $schema->create($name, static function (Blueprint $table): void {
            $table->id();
            $table->string('label', 32)->nullable();
            $table->integer('quantity')->default(7);
            $table->decimal('amount', 12, 2);
        });
        $columns = $schema->inspectColumns($name);
        expect(array_column($columns, 'name'))->toBe(['id', 'label', 'quantity', 'amount'])
            ->and(array_column($columns, 'ordinal'))->toBe([1, 2, 3, 4])
            ->and($columns[1]['table'])->toBe($name)
            ->and($columns[1]['namespace'])->not->toBeEmpty()
            ->and($columns[1]['nativeType'])->not->toBeEmpty()
            ->and($columns[1]['declaredNotNull'])->toBeFalse()
            ->and($columns[2]['declaredNotNull'])->toBeTrue()
            ->and($columns[2]['nativeDefault'])->toContain('7')
            ->and($columns[1]['generated'])->toBeFalse()
            ->and($columns[1]['characterMaximumLength'])->toBe($driver === 'sqlite' ? null : 32)
            ->and($columns[3]['numericPrecision'])->toBe($driver === 'sqlite' ? null : 12)
            ->and($columns[3]['numericScale'])->toBe($driver === 'sqlite' ? null : 2)
            ->and($columns[1]['collation'] === null)->toBe($driver === 'sqlite')
            ->and($columns[0]['nativeIdentity'])->toBe(match ($driver) {
                'sqlite' => true,
                'pgsql' => false, // BIGSERIAL is a sequence default, not native identity.
                default => true,
            });
    } finally {
        $schema->dropIfExists($name);
    }
    expect(fn(): array => $schema->inspectColumns($name))->toThrow(SchemaException::class);
})->with('dblayer_drivers');

it('reads explicit SQLite column collations without confusing expression and index clauses', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $connection->statement(<<<'SQL'
        CREATE TABLE collation_declarations (
            id INTEGER PRIMARY KEY,
            label TEXT COLLATE NOCASE,
            "quoted,column" TEXT COLLATE "RTRIM",
            plain TEXT CHECK (plain COLLATE NOCASE <> ''),
            generated TEXT AS (label COLLATE RTRIM),
            UNIQUE (plain COLLATE NOCASE)
        )
        SQL);
    $columns = array_column($schema->inspectColumns('collation_declarations'), 'collation', 'name');
    expect($columns)->toBe([
        'id' => null,
        'label' => 'NOCASE',
        'quoted,column' => 'RTRIM',
        'plain' => null,
        'generated' => null,
    ])->and($schema->compareColumns('collation_declarations', ['label' => ['collation' => 'NOCASE']]))->toBe([]);
});

it('reads native SQLite generated expressions with original nested text', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $connection->statement(<<<'SQL'
        CREATE TABLE generated_declarations (
            id INTEGER PRIMARY KEY,
            label TEXT DEFAULT ('AS (ignored)'),
            short TEXT AS (printf('%s,)', label /* preserve */)) VIRTUAL,
            full TEXT GENERATED ALWAYS AS (upper(coalesce(label, ''))) STORED
        )
        SQL);
    $columns = array_column($schema->inspectColumns('generated_declarations'), null, 'name');
    expect($columns['label']['generated'])->toBeFalse()
        ->and($columns['label']['generatedExpression'])->toBeNull()
        ->and($columns['short']['generated'])->toBeTrue()
        ->and($columns['short']['generatedExpression'])->toBe("printf('%s,)', label /* preserve */)")
        ->and($columns['full']['generated'])->toBeTrue()
        ->and($columns['full']['generatedExpression'])->toBe("upper(coalesce(label, ''))")
        ->and($schema->compareColumns('generated_declarations', ['full' => ['generatedExpression' => "upper(coalesce(label, ''))"]]))->toBe([]);
});

it('distinguishes SQLite rowid identity aliases from ordinary primary keys', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $definitions = [
        'identity_plain' => '(id INTEGER PRIMARY KEY, label TEXT)',
        'identity_auto' => '(id INTEGER PRIMARY KEY AUTOINCREMENT, label TEXT)',
        'identity_desc' => '(id INTEGER PRIMARY KEY DESC, label TEXT)',
        'identity_int' => '(id INT PRIMARY KEY, label TEXT)',
        'identity_composite' => '(id INTEGER, label TEXT, PRIMARY KEY (id, label))',
        'identity_without' => '(id INTEGER PRIMARY KEY, label TEXT) WITHOUT ROWID',
        'identity_table_pk' => '(id INTEGER, label TEXT, PRIMARY KEY (id DESC))',
        'identity_table_auto' => '(id INTEGER, label TEXT, PRIMARY KEY (id AUTOINCREMENT))',
        'identity_quoted_auto' => '(id INTEGER PRIMARY KEY, "AUTOINCREMENT" TEXT DEFAULT \'AUTOINCREMENT\')',
    ];
    foreach ($definitions as $table => $definition) {
        $connection->statement('CREATE TABLE ' . $table . ' ' . $definition);
        $columns = $schema->inspectColumns($table);
        expect($columns[0]['nativeIdentity'])->toBe(in_array($table, ['identity_plain', 'identity_auto', 'identity_table_pk', 'identity_table_auto', 'identity_quoted_auto'], true))
            ->and($columns[1]['nativeIdentity'])->toBeFalse()
            ->and($columns[0]['sqliteAutoincrement'])->toBe(in_array($table, ['identity_auto', 'identity_table_auto'], true))
            ->and($columns[1]['sqliteAutoincrement'])->toBeFalse();
    }
    expect($schema->compareColumns('identity_auto', ['id' => ['nativeIdentity' => true, 'sqliteAutoincrement' => true]]))->toBe([])
        ->and($schema->compareColumns('identity_plain', ['id' => ['sqliteAutoincrement' => true]]))->toBe([
            ['column' => 'id', 'attribute' => 'sqliteAutoincrement', 'reason' => 'mismatch', 'expected' => true, 'actual' => false],
        ]);
});

it('uses explicit case-sensitive native collations in indexed character columns', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'collation_matrix');
    $connection = DB::connection('collation_matrix');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('collation_items');
    $collation = match ($driver) {
        'mysql', 'mariadb' => 'utf8mb4_bin',
        'pgsql' => 'pg_catalog.C',
        'sqlite' => 'BINARY',
        'mssql' => 'Latin1_General_100_BIN2',
        default => throw new LogicException('Unsupported test driver.'),
    };

    try {
        $schema->create($name, static function (Blueprint $table) use ($collation): void {
            $table->integer('id')->primary();
            $table->string('label', 32)->collation($collation)->unique();
        });
        expect($connection->table($name)->insert([
            ['id' => 1, 'label' => 'Alpha'],
            ['id' => 2, 'label' => 'alpha'],
        ]))->toBeTrue();
        expect($connection->table($name)->where('label', 'Alpha')->count())->toBe(1)
            ->and($connection->table($name)->where('label', 'alpha')->count())->toBe(1)
            ->and(fn(): bool => $connection->table($name)->insert(['id' => 3, 'label' => 'Alpha']))
            ->toThrow(QueryException::class);
        expect($connection->table($name)->count())->toBe(2);
    } finally {
        $schema->dropIfExists($name);
    }
})->with('dblayer_drivers');

it('qualifies MariaDB explicit metadata locking across an implicit-commit CHECK drop', function (): void {
    dblayerAddConnectionForDriver('mariadb', 'maria_drop_owner');
    dblayerAddConnectionForDriver('mariadb', 'maria_drop_contender');
    $owner = DB::connection('maria_drop_owner');
    $contender = DB::connection('maria_drop_contender');
    $schema = new SchemaManager($owner);
    $name = dblayerTable('maria_lock_check');
    $check = dblayerTable('maria_lock_positive');
    $pdo = $owner->getPdo();

    try {
        $schema->create($name, static function (Blueprint $table) use ($check): void {
            $table->integer('id')->primary();
            $table->check($check, CheckPredicate::compare('id', '>', 0));
        });
        $contender->statement('SET SESSION lock_wait_timeout = 1');
        expect(schemaNativeScalar($pdo, 'SELECT @@session.autocommit'))->toBeIn([1, '1'])
            ->and(schemaNativeScalar($pdo, 'SELECT @@session.innodb_table_locks'))->toBeIn([1, '1']);
        $pdo->exec('SET SESSION autocommit = 0');
        try {
            $pdo->exec('LOCK TABLES ' . $name . ' WRITE');
            try {
                expect(array_column($schema->inspectChecks($name), 'name'))->toBe([$check]);
                expect(fn(): bool => $contender->statement('ALTER TABLE ' . $name . ' DROP CONSTRAINT ' . $check))
                    ->toThrow(ConnectionException::class);
                $pdo->exec('ALTER TABLE ' . $name . ' DROP CONSTRAINT ' . $check);
                expect($schema->inspectChecks($name))->toBe([]);
                expect(fn(): bool => $contender->statement('ALTER TABLE ' . $name . ' ADD COLUMN blocked INT'))
                    ->toThrow(ConnectionException::class);
            } finally {
                $pdo->exec('UNLOCK TABLES');
            }
        } finally {
            $pdo->exec('SET SESSION autocommit = 1');
        }
        expect(schemaNativeScalar($pdo, 'SELECT @@session.autocommit'))->toBeIn([1, '1'])
            ->and($schema->inspectChecks($name))->toBe([]);
        expect($contender->statement('ALTER TABLE ' . $name . ' ADD COLUMN blocked INT'))->toBeTrue()
            ->and($schema->hasColumn($name, 'blocked'))->toBeTrue();
    } finally {
        $schema->dropIfExists($name);
    }
});

it('exposes MariaDB session-local temporary table shadowing in native catalog metadata', function (): void {
    dblayerAddConnectionForDriver('mariadb', 'maria_shadow_owner');
    dblayerAddConnectionForDriver('mariadb', 'maria_shadow_contender');
    $owner = DB::connection('maria_shadow_owner')->getPdo();
    $contender = DB::connection('maria_shadow_contender')->getPdo();
    $table = dblayerTable('maria_shadow');
    $catalog = "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '" . $table . "' AND table_type = 'TEMPORARY'";

    $owner->exec('CREATE TABLE ' . $table . ' (id INTEGER PRIMARY KEY)');
    try {
        expect(schemaNativeScalar($owner, $catalog))->toBeIn([0, '0']);
        $owner->exec('CREATE TEMPORARY TABLE ' . $table . ' (id INTEGER PRIMARY KEY)');
        try {
            $owner->exec('INSERT INTO ' . $table . ' (id) VALUES (2)');
            expect(schemaNativeScalar($owner, $catalog))->toBeIn([1, '1'])
                ->and(schemaNativeScalar($contender, $catalog))->toBeIn([0, '0'])
                ->and(schemaNativeScalar($owner, 'SELECT id FROM ' . $table))->toBeIn([2, '2'])
                ->and(schemaNativeScalar($contender, 'SELECT COUNT(*) FROM ' . $table))->toBeIn([0, '0']);
        } finally {
            $owner->exec('DROP TEMPORARY TABLE ' . $table);
        }
        expect(schemaNativeScalar($owner, $catalog))->toBeIn([0, '0']);
    } finally {
        $owner->exec('DROP TABLE ' . $table);
    }
});

it('demonstrates MariaDB external table-lock ownership without an active native transaction', function (): void {
    dblayerAddConnectionForDriver('mariadb', 'maria_external_lock_owner');
    dblayerAddConnectionForDriver('mariadb', 'maria_external_lock_contender');
    $owner = DB::connection('maria_external_lock_owner')->getPdo();
    $contender = DB::connection('maria_external_lock_contender');
    $table = dblayerTable('maria_external_lock');

    $owner->exec('CREATE TABLE ' . $table . ' (id INTEGER PRIMARY KEY) ENGINE=MyISAM');
    try {
        $contender->statement('SET SESSION lock_wait_timeout = 1');
        $owner->exec('LOCK TABLES ' . $table . ' WRITE');
        try {
            expect(schemaNativeScalar($owner, 'SELECT @@session.autocommit'))->toBeIn([1, '1'])
                ->and(schemaNativeScalar($owner, 'SELECT @@session.in_transaction'))->toBeIn([0, '0'])
                ->and($owner->inTransaction())->toBeFalse()
                ->and(fn(): bool => $contender->statement('ALTER TABLE ' . $table . ' ADD COLUMN blocked INT'))
                ->toThrow(ConnectionException::class);
        } finally {
            $owner->exec('UNLOCK TABLES');
        }
        expect($contender->statement('ALTER TABLE ' . $table . ' ADD COLUMN blocked INT'))->toBeTrue();
    } finally {
        $owner->exec('DROP TABLE ' . $table);
    }
});

it('guards MariaDB CHECK removal without dropping other constraint kinds', function (): void {
    dblayerAddConnectionForDriver('mariadb', 'maria_typed_drop');
    $connection = DB::connection('maria_typed_drop');
    $schema = new SchemaManager($connection);
    $parent = dblayerTable('maria_typed_parent');
    $child = dblayerTable('maria_typed_child');
    $check = dblayerTable('maria_typed_check');
    $fk = dblayerTable('maria_typed_fk');
    $unique = dblayerTable('maria_typed_unique');

    try {
        $schema->create($parent, static fn(Blueprint $table) => $table->integer('id')->primary());
        $schema->create($child, static function (Blueprint $table) use ($parent, $check, $fk, $unique): void {
            $table->integer('id')->primary();
            $table->integer('parent_id')->nullable();
            $table->integer('label');
            $table->unique('label', $unique);
            $table->foreign('parent_id', $fk)->references('id')->on($parent);
            $table->check($check, CheckPredicate::compare('id', '>', 0));
        });

        foreach ([$fk, $unique, 'PRIMARY', 'missing_check'] as $wrong) {
            expect(fn() => $schema->table($child, static fn(Blueprint $table) => $table->dropCheck($wrong)))
                ->toThrow(SchemaException::class, 'missing, ambiguous or belongs to another kind');
        }
        expect(fn() => $schema->table($child, static function (Blueprint $table) use ($check): void {
            $table->integer('extra')->nullable();
            $table->dropCheck($check);
        }))->toThrow(SchemaException::class, 'standalone ALTER')
            ->and($schema->hasColumn($child, 'extra'))->toBeFalse()
            ->and(array_column($schema->inspectChecks($child), 'name'))->toBe([$check])
            ->and(array_column($schema->inspectForeignKeyColumns($child), 'name'))->toBe([$fk])
            ->and($schema->inspectPrimaryKeyColumns($child))->toBe(['id'])
            ->and(array_column($schema->inspectIndexColumns($child), 'index'))->toContain($unique);

        $writer = $connection->getPdo();
        $database = $connection->getDatabaseName();
        expect(schemaNativeScalar($writer, 'SELECT DATABASE()'))->toBe($database);
        $schema->table($database . '.' . $child, static fn(Blueprint $table) => $table->dropCheck($check));

        expect($schema->inspectChecks($child))->toBe([])
            ->and(array_column($schema->inspectForeignKeyColumns($child), 'name'))->toBe([$fk])
            ->and(array_column($schema->inspectIndexColumns($child), 'index'))->toContain($unique)
            ->and($connection->getPdo())->toBe($writer)
            ->and(schemaNativeScalar($writer, 'SELECT @@SESSION.autocommit'))->toBeIn([1, '1'])
            ->and($writer->inTransaction())->toBeFalse();
    } finally {
        $schema->dropIfExists($child);
        $schema->dropIfExists($parent);
    }
});

it('rejects MariaDB guarded CHECK removal against a temporary shadow or active transaction', function (): void {
    dblayerAddConnectionForDriver('mariadb', 'maria_guard_shadow');
    $connection = DB::connection('maria_guard_shadow');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('maria_guard_shadow');
    $check = dblayerTable('maria_guard_positive');
    $writer = $connection->getPdo();

    try {
        $schema->create($name, static function (Blueprint $table) use ($check): void {
            $table->integer('id')->primary();
            $table->check($check, CheckPredicate::compare('id', '>', 0));
        });
        $writer->exec('CREATE TEMPORARY TABLE ' . $name . ' (id INTEGER PRIMARY KEY)');
        try {
            expect(fn() => $schema->table($name, static fn(Blueprint $table) => $table->dropCheck($check)))
                ->toThrow(SchemaException::class);
        } finally {
            $writer->exec('DROP TEMPORARY TABLE ' . $name);
        }
        $connection->begin();
        try {
            expect(fn() => $schema->table($name, static fn(Blueprint $table) => $table->dropCheck($check)))
                ->toThrow(SchemaException::class)
                ->and($connection->managedTransactionLevel())->toBe(1);
        } finally {
            $connection->rollbackTransaction();
        }
        expect(array_column($schema->inspectChecks($name), 'name'))->toBe([$check])
            ->and($writer->inTransaction())->toBeFalse();
        $schema->table($name, static fn(Blueprint $table) => $table->dropCheck($check));
        expect($schema->inspectChecks($name))->toBe([]);
    } finally {
        $schema->dropIfExists($name);
    }
});

it('preserves MariaDB caller-owned explicit locks when a private guarded drop cannot proceed', function (): void {
    dblayerAddConnectionForDriver('mariadb', 'maria_guard_owner');
    dblayerAddConnectionForDriver('mariadb', 'maria_guard_other');
    $connection = DB::connection('maria_guard_owner');
    $other = DB::connection('maria_guard_other');
    $writer = $connection->getPdo();
    $schema = new SchemaManager($connection);
    $target = dblayerTable('maria_guard_target');
    $check = dblayerTable('maria_guard_check');
    $locked = dblayerTable('maria_guard_caller_lock');

    try {
        $schema->create($target, static function (Blueprint $table) use ($check): void {
            $table->integer('id')->primary();
            $table->check($check, CheckPredicate::compare('id', '>', 0));
        });
        $writer->exec('CREATE TABLE ' . $locked . ' (id INTEGER PRIMARY KEY) ENGINE=MyISAM');
        $other->statement('SET SESSION lock_wait_timeout = 1');
        $writer->exec('SET SESSION lock_wait_timeout = 1');
        $writer->exec('LOCK TABLES ' . $locked . ' WRITE');
        try {
            // Whether the caller catalog is readable under this lock is server-dependent.
            // Neither a successful private drop nor a rejected preflight may release it.
            try {
                $schema->table($target, static fn(Blueprint $table) => $table->dropCheck($check));
            } catch (SchemaException|ConnectionException) {
            }
            expect(fn(): bool => $other->statement('ALTER TABLE ' . $locked . ' ADD COLUMN blocked INTEGER'))
                ->toThrow(ConnectionException::class)
                ->and(schemaNativeScalar($writer, 'SELECT @@SESSION.autocommit'))->toBeIn([1, '1']);
        } finally {
            $writer->exec('UNLOCK TABLES');
        }
        expect($other->statement('ALTER TABLE ' . $locked . ' ADD COLUMN blocked INTEGER'))->toBeTrue();
    } finally {
        $schema->dropIfExists($target);
        $schema->dropIfExists($locked);
    }
});

it('rejects network guarded constraint drops while an independent writer owns a conflicting lock', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'guard_lock_owner');
    dblayerAddConnectionForDriver($driver, 'guard_lock_contender');
    $owner = DB::connection('guard_lock_owner');
    $contender = DB::connection('guard_lock_contender');
    $schema = new SchemaManager($owner);
    $guarded = new SchemaManager($contender);
    $name = dblayerTable('guard_lock_items');
    $check = dblayerTable('guard_lock_positive');

    try {
        $schema->create($name, static function (Blueprint $table) use ($check): void {
            $table->integer('id')->primary();
            $table->check($check, CheckPredicate::compare('id', '>', 0));
        });
        expect($owner->table($name)->insert(['id' => 1]))->toBeTrue();
        if ($driver === 'pgsql') {
            $contender->statement("SET lock_timeout = '250ms'");
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            $contender->statement('SET SESSION lock_wait_timeout = 1');
        } else {
            $contender->unprepared('SET LOCK_TIMEOUT 250');
        }
        $owner->begin();
        try {
            $owner->statement('UPDATE ' . $name . ' SET id = 2 WHERE id = 1');
            $retryCalls = 0;
            try {
                $contender->withQueryRetryPolicy(
                    static function () use (&$retryCalls): bool {
                        $retryCalls++;

                        return false;
                    },
                    static fn() => $guarded->table($name, static fn(Blueprint $table) => $table->dropCheck($check)),
                );
                \PHPUnit\Framework\Assert::fail('Expected a native lock timeout.');
            } catch (ConnectionException $failure) {
                if ($driver === 'pgsql') {
                    expect($failure->nativeSqlState())->toBe('55P03');
                } else {
                    expect($failure->nativeDriverCode())->toBe($driver === 'mssql' ? 1222 : 1205);
                }
            }
            expect($retryCalls)->toBe(0)
                ->and($owner->managedTransactionLevel())->toBe(1)
                ->and($contender->managedTransactionLevel())->toBe(0);
        } finally {
            $owner->rollbackTransaction();
        }
        expect(array_column($guarded->inspectChecks($name), 'name'))->toBe([$check])
            ->and($owner->table($name)->count())->toBe(1);
        $guarded->table($name, static fn(Blueprint $table) => $table->dropCheck($check));
        expect($guarded->inspectChecks($name))->toBe([]);
    } finally {
        $schema->dropIfExists($name);
    }
})->with(['pgsql', 'mssql', 'mysql', 'mariadb']);

it('rejects MySQL-family native constraint removal after an observer changes the namespace', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'native_drop_namespace');
    $connection = DB::connection('native_drop_namespace');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('native_drop_namespace_items');
    $writer = $connection->getPdo();
    $database = schemaNativeScalar($writer, 'SELECT DATABASE()');
    if (!is_string($database)) {
        throw new RuntimeException('Expected a selected native database.');
    }
    Blueprint::assertUnqualifiedIdentifier($database);
    $schema->create($name, static fn(Blueprint $table) => $table->integer('id')->primary());
    $changed = false;
    $listener = static function (QueryExecuting $event) use ($connection, $writer, &$changed): void {
        if ($event->connection === $connection && str_contains(strtoupper($event->sql), 'DROP PRIMARY KEY')) {
            $changed = $writer->exec('USE information_schema') !== false;
        }
    };

    try {
        Events::listen('db.query.executing', $listener);
        try {
            expect(fn() => $schema->table($name, static fn(Blueprint $table) => $table->dropPrimary()))
                ->toThrow(SchemaException::class, 'lost its original database namespace');
            expect($changed)->toBeTrue();
        } finally {
            Events::forget('db.query.executing', $listener);
            $connection->reconnect(true);
        }
        expect(schemaNativeScalar($connection->getPdo(), 'SELECT DATABASE()'))->toBe($database)
            ->and($schema->inspectPrimaryKeyColumns($name))->toBe(['id']);
        $schema->table($name, static fn(Blueprint $table) => $table->dropPrimary());
        expect($schema->inspectPrimaryKeyColumns($name))->toBe([]);
    } finally {
        $schema->dropIfExists($name);
    }
})->with(['mysql', 'mariadb']);

it('guards SQL Server typed constraint drops and preserves other constraint kinds', function (): void {
    dblayerAddConnectionForDriver('mssql', 'mssql_guarded_drop');
    $connection = DB::connection('mssql_guarded_drop');
    $schema = new SchemaManager($connection);
    $parent = dblayerTable('guarded_ms_parent');
    $child = dblayerTable('guarded_ms_child');
    $pk = dblayerTable('guarded_ms_pk');
    $fk = dblayerTable('guarded_ms_fk');
    $check = dblayerTable('guarded_ms_check');

    try {
        $schema->create($parent, static fn(Blueprint $table) => $table->integer('id')->primary());
        $schema->create($child, static function (Blueprint $table) use ($parent, $pk, $fk, $check): void {
            $table->integer('id');
            $table->primary('id', $pk);
            $table->integer('parent_id')->nullable();
            $table->foreign('parent_id', $fk)->references('id')->on($parent);
            $table->check($check, CheckPredicate::compare('id', '>', 0));
        });
        expect(fn() => $schema->table($child, static fn(Blueprint $table) => $table->dropForeign($check)))->toThrow(SchemaException::class)
            ->and(fn() => $schema->table($child, static fn(Blueprint $table) => $table->dropCheck($fk)))->toThrow(SchemaException::class)
            ->and(fn() => $schema->table($child, static fn(Blueprint $table) => $table->dropPrimary($check)))->toThrow(SchemaException::class)
            ->and($schema->inspectPrimaryKeyColumns($child))->toBe(['id'])
            ->and(array_column($schema->inspectChecks($child), 'name'))->toBe([$check])
            ->and(array_column($schema->inspectForeignKeyColumns($child), 'name'))->toBe([$fk])
            ->and($connection->managedTransactionLevel())->toBe(0);
        $schema->table($child, static function (Blueprint $table) use ($check, $fk, $pk): void {
            $table->dropCheck($check);
            $table->dropForeign($fk);
            $table->dropPrimary($pk);
        });
        expect($schema->inspectChecks($child))->toBe([])
            ->and($schema->inspectForeignKeyColumns($child))->toBe([])
            ->and($schema->inspectPrimaryKeyColumns($child))->toBe([])
            ->and($connection->managedTransactionLevel())->toBe(0);
    } finally {
        $schema->dropIfExists($child);
        $schema->dropIfExists($parent);
    }
});

it('guards PostgreSQL explicit and default primary-key constraint names', function (): void {
    dblayerAddConnectionForDriver('pgsql', 'pg_guarded_primary');
    $connection = DB::connection('pg_guarded_primary');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('guarded_pg_pk');
    $pk = dblayerTable('guarded_pg_actual_pk');
    $default = $name . '_pkey';

    try {
        $schema->create($name, static function (Blueprint $table) use ($pk, $default): void {
            $table->integer('id');
            $table->primary('id', $pk);
            $table->check($default, CheckPredicate::compare('id', '>', 0));
        });
        expect(fn() => $schema->table($name, static fn(Blueprint $table) => $table->dropPrimary($default)))->toThrow(SchemaException::class)
            ->and(fn() => $schema->table($name, static fn(Blueprint $table) => $table->dropPrimary()))->toThrow(SchemaException::class)
            ->and($schema->inspectPrimaryKeyColumns($name))->toBe(['id'])
            ->and(array_column($schema->inspectChecks($name), 'name'))->toBe([$default]);
        $schema->table($name, static fn(Blueprint $table) => $table->dropPrimary($pk));
        expect($schema->inspectPrimaryKeyColumns($name))->toBe([])
            ->and(array_column($schema->inspectChecks($name), 'name'))->toBe([$default]);
    } finally {
        $schema->dropIfExists($name);
    }
});

it('guards PostgreSQL generic constraint drops by their native kind', function (): void {
    dblayerAddConnectionForDriver('pgsql', 'pg_guarded_drop');
    $connection = DB::connection('pg_guarded_drop');
    $schema = new SchemaManager($connection);
    $parent = dblayerTable('guarded_pg_parent');
    $child = dblayerTable('guarded_pg_child');
    $fk = dblayerTable('guarded_pg_fk');
    $check = dblayerTable('guarded_pg_check');

    try {
        $schema->create($parent, static fn(Blueprint $table) => $table->integer('id')->primary());
        $schema->create($child, static function (Blueprint $table) use ($parent, $fk, $check): void {
            $table->integer('id')->primary();
            $table->integer('parent_id')->nullable();
            $table->foreign('parent_id', $fk)->references('id')->on($parent);
            $table->check($check, CheckPredicate::compare('id', '>', 0));
        });
        expect(fn() => $schema->table($child, static fn(Blueprint $table) => $table->dropForeign($check)))->toThrow(SchemaException::class)
            ->and(fn() => $schema->table($child, static fn(Blueprint $table) => $table->dropCheck($fk)))->toThrow(SchemaException::class)
            ->and(array_column($schema->inspectChecks($child), 'name'))->toBe([$check])
            ->and(array_column($schema->inspectForeignKeyColumns($child), 'name'))->toBe([$fk])
            ->and($connection->managedTransactionLevel())->toBe(0);
        $connection->begin();
        try {
            $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            expect(fn() => $schema->table($child, static fn(Blueprint $table) => $table->dropCheck($check)))->toThrow(SchemaException::class)
                ->and($connection->managedTransactionLevel())->toBe(1)
                ->and($schema->inspectChecks($child))->toHaveCount(1);
        } finally {
            $connection->rollbackTransaction();
        }
        $schema->table($child, static function (Blueprint $table) use ($check, $fk): void {
            $table->dropCheck($check);
            $table->dropForeign($fk);
        });
        expect($schema->inspectChecks($child))->toBe([])
            ->and($schema->inspectForeignKeyColumns($child))->toBe([])
            ->and($connection->managedTransactionLevel())->toBe(0);
    } finally {
        $schema->dropIfExists($child);
        $schema->dropIfExists($parent);
    }
});

it('enforces named CHECK constraints on writes and preserves SQL unknown semantics', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'named_check_create');
    $connection = DB::connection('named_check_create');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('checked_items');
    $constraint = dblayerTable('quantity_valid');

    try {
        $schema->create($name, static function (Blueprint $table) use ($constraint): void {
            $table->integer('id')->primary();
            $table->integer('quantity')->nullable();
            $table->integer('minimum');
            $table->check($constraint, CheckPredicate::allOf(
                CheckPredicate::compareColumns('quantity', '>=', 'minimum'),
                CheckPredicate::negate(CheckPredicate::in('quantity', [99, 100])),
            ));
        });

        $checks = $schema->inspectChecks($name);
        expect(array_column($checks, 'name'))->toBe([$constraint])
            ->and($checks[0]['expression'])->toContain('quantity')
            ->and($checks[0]['enabled'])->toBe(in_array($driver, ['mysql', 'mssql'], true) ? true : null)
            ->and($checks[0]['validated'])->toBe(in_array($driver, ['pgsql', 'mssql'], true) ? true : null);

        $expression = $checks[0]['expression'];
        expect($schema->compareCheck($name, $constraint, ['expression' => $expression]))->toBe([])
            ->and($schema->compareCheck($name, $constraint, ['expression' => '1 = 1']))->toBe([
                ['attribute' => 'expression', 'expected' => '1 = 1', 'actual' => $expression],
            ])
            ->and($schema->compareCheck($name, 'absent_check', ['expression' => $expression]))->toBe([
                ['attribute' => 'expression', 'expected' => $expression, 'actual' => null],
            ])
            ->and($schema->compareCheck($name, $constraint, ['expression' => $expression, 'enabled' => true]))->toBe(
                in_array($driver, ['mysql', 'mssql'], true) ? [] : [
                    ['attribute' => 'enabled', 'expected' => true, 'actual' => null],
                ],
            );

        expect($connection->table($name)->insert([
            ['id' => 1, 'quantity' => 5, 'minimum' => 3],
            ['id' => 2, 'quantity' => null, 'minimum' => 3],
        ]))->toBeTrue();
        expect(fn(): bool => $connection->table($name)->insert(['id' => 3, 'quantity' => 2, 'minimum' => 3]))
            ->toThrow(QueryException::class)
            ->and(fn(): bool => $connection->table($name)->insert(['id' => 4, 'quantity' => 99, 'minimum' => 3]))
            ->toThrow(QueryException::class)
            ->and(fn(): int => $connection->table($name)->where('id', 1)->update(['quantity' => 1]))
            ->toThrow(QueryException::class);
        expect($connection->table($name)->count())->toBe(2);
    } finally {
        $schema->dropIfExists($name);
    }
})->with('dblayer_drivers');

it('extracts native SQLite CHECK definitions with quoted names and namespace isolation', function (): void {
    $connection = schemaTestConnection();
    $pdo = $connection->getPdo();
    $pdo->exec("ATTACH DATABASE ':memory:' AS auxiliary");
    $pdo->exec(<<<'SQL'
        CREATE TABLE main.checked_native (
            id INTEGER PRIMARY KEY,
            quantity INTEGER CHECK (quantity >= 0),
            description TEXT DEFAULT 'CHECK (ignored)',
            "CHECK" TEXT,
            computed INTEGER GENERATED ALWAYS AS (length(description)) VIRTUAL,
            CONSTRAINT "quoted ""name" CHECK (round(coalesce(quantity, 0), 2) >= 0),
            CONSTRAINT [with space] CHECK (description IN ('active)', 'it''s ok'))
        ) STRICT
        SQL);
    $pdo->exec('CREATE TEMP TABLE checked_native (quantity INTEGER CHECK (quantity > 10))');
    $pdo->exec('CREATE TABLE auxiliary.checked_native (quantity INTEGER CHECK (quantity > 20))');
    $schema = new SchemaManager($connection);

    expect($schema->inspectChecks('checked_native'))->toBe([
        ['name' => null, 'expression' => 'quantity > 10', 'enabled' => null, 'validated' => null],
    ])->and($schema->inspectChecks('auxiliary.checked_native'))->toBe([
        ['name' => null, 'expression' => 'quantity > 20', 'enabled' => null, 'validated' => null],
    ])->and($schema->inspectChecks('main.checked_native'))->toBe([
        ['name' => null, 'expression' => 'quantity >= 0', 'enabled' => null, 'validated' => null],
        ['name' => 'quoted "name', 'expression' => 'round(coalesce(quantity, 0), 2) >= 0', 'enabled' => null, 'validated' => null],
        ['name' => 'with space', 'expression' => "description IN ('active)', 'it''s ok')", 'enabled' => null, 'validated' => null],
    ])->and($schema->compareCheck('main.checked_native', 'quoted "name', [
        'expression' => 'round(coalesce(quantity, 0), 2) >= 0',
    ]))->toBe([]);
});

it('rejects malformed CHECK drift expectations at the public schema boundary', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $connection->statement('CREATE TABLE expectation_checks (id INTEGER CONSTRAINT positive CHECK (id > 0))');

    foreach ([[], ['expression' => 1], ['expression' => ' '], ['expression' => 'id > 0', 'enabled' => 1],
        ['expression' => 'id > 0', 'validated' => null], ['expression' => 'id > 0', 'unknown' => true]] as $expected) {
        expect(fn(): array => $schema->compareCheck('expectation_checks', 'positive', $expected))->toThrow(SchemaException::class);
    }
    expect($schema->compareCheck('expectation_checks', 'positive', ['expression' => 'id > 0']))->toBe([]);
});

it('preserves duplicate explicit SQLite CHECK names and rejects ambiguous comparison', function (): void {
    $connection = schemaTestConnection();
    $connection->getPdo()->exec('CREATE TABLE ambiguous_checks (id INT, CONSTRAINT repeated CHECK (id > 0), CONSTRAINT repeated CHECK (id < 10))');
    $schema = new SchemaManager($connection);

    expect(array_column($schema->inspectChecks('ambiguous_checks'), 'name'))->toBe(['repeated', 'repeated'])
        ->and(fn(): array => $schema->compareCheck('ambiguous_checks', 'repeated', ['expression' => 'id > 0']))
        ->toThrow(SchemaException::class, 'Ambiguous');
});

it('validates existing rows when adding CHECK and permits writes after dropping it', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'named_check_alter');
    $connection = DB::connection('named_check_alter');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('checked_alter');
    $constraint = dblayerTable('quantity_positive');

    try {
        $schema->create($name, static function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->integer('quantity');
        });
        $add = static function (Blueprint $table) use ($constraint): void {
            $table->check($constraint, CheckPredicate::compare('quantity', '>=', 0));
        };
        expect($schema->inspectChecks($name))->toBe([])
            ->and($connection->table($name)->insert(['id' => 1, 'quantity' => -1]))->toBeTrue();
        schemaExpectConstraintDdlFailure(fn() => $schema->table($name, $add), $driver);
        expect($schema->inspectChecks($name))->toBe([]);
        $connection->table($name)->where('id', 1)->update(['quantity' => 1]);
        $schema->table($name, $add);
        $checks = $schema->inspectChecks($name);
        expect(array_column($checks, 'name'))->toBe([$constraint])
            ->and($checks[0]['expression'])->toContain('quantity');
        expect(fn(): bool => $connection->table($name)->insert(['id' => 2, 'quantity' => -1]))
            ->toThrow(QueryException::class);
        $schema->table($name, static fn(Blueprint $table) => $table->dropCheck($constraint));
        expect($schema->inspectChecks($name))->toBe([])
            ->and($connection->table($name)->insert(['id' => 2, 'quantity' => -1]))->toBeTrue();
    } finally {
        $schema->dropIfExists($name);
    }
})->with('dblayer_drivers');

it('alters native nullability while preserving existing column values', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'native_nullability');
    $connection = DB::connection('native_nullability');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('nullable_items');

    try {
        $schema->create($name, static function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->integer('quantity')->nullable();
        });
        $connection->table($name)->insert(['id' => 1, 'quantity' => null]);
        schemaExpectConstraintDdlFailure(fn() => $schema->table($name, static fn(Blueprint $table) => $table->setNotNull('quantity')), $driver, true);
        $connection->table($name)->where('id', 1)->update(['quantity' => 5]);
        $schema->table($name, static fn(Blueprint $table) => $table->setNotNull('quantity'));
        expect(fn(): bool => $connection->table($name)->insert(['id' => 2, 'quantity' => null]))
            ->toThrow(QueryException::class);
        $schema->table($name, static fn(Blueprint $table) => $table->dropNotNull('quantity'));
        expect($connection->table($name)->insert(['id' => 2, 'quantity' => null]))->toBeTrue()
            ->and(dblayerTestInt($connection->table($name)->where('id', 1)->value('quantity')))->toBe(5);
    } finally {
        $schema->dropIfExists($name);
    }
})->with(static fn(): array => array_values(array_intersect(dblayerAvailableDrivers(), ['pgsql', 'sqlite'])));

it('reads rewritten SQLite CHECK declarations after native rename and drop', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $pdo = $connection->getPdo();
    $pdo->exec(<<<'SQL'
        CREATE TABLE renamed_checks (
            quantity INTEGER CHECK (quantity < 100),
            description TEXT DEFAULT 'CHECK (quantity)',
            CONSTRAINT valid_quantity CHECK (coalesce(quantity, 0) >= 0)
        )
        SQL);
    $pdo->exec('ALTER TABLE renamed_checks RENAME COLUMN quantity TO amount');
    $schema->rename('renamed_checks', 'current_checks');
    $checks = $schema->inspectChecks('current_checks');
    expect(array_column($checks, 'name'))->toBe([null, 'valid_quantity'])
        ->and($checks[0]['expression'])->toContain('amount')
        ->and($checks[1]['expression'])->toContain('amount')
        ->and($schema->compareCheck('current_checks', 'valid_quantity', [
            'expression' => $checks[1]['expression'],
        ]))->toBe([]);

    $schema->table('current_checks', static fn(Blueprint $table) => $table->dropCheck('valid_quantity'));
    expect($schema->inspectChecks('current_checks'))->toBe([$checks[0]])
        ->and($connection->table('current_checks')->insert(['amount' => -1]))->toBeTrue()
        ->and(fn(): bool => $connection->table('current_checks')->insert(['amount' => 100]))
        ->toThrow(QueryException::class);
});

it('rejects wrong-kind and ambiguous SQLite constraint drops without changing the schema', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $connection->statement('CREATE TABLE guarded_parent (id INTEGER PRIMARY KEY)');
    $connection->statement(<<<'SQL'
        CREATE TABLE guarded_child (
            id INTEGER PRIMARY KEY,
            parent_id INTEGER,
            quantity INTEGER CONSTRAINT duplicate NOT NULL,
            CONSTRAINT Duplicate CHECK (quantity > 0),
            CONSTRAINT valid_quantity CHECK (quantity < 100),
            CONSTRAINT parent_fk FOREIGN KEY (parent_id) REFERENCES guarded_parent(id)
        )
        SQL);
    expect(fn() => $schema->table('guarded_child', static fn(Blueprint $table) => $table->dropForeign('valid_quantity')))->toThrow(SchemaException::class)
        ->and(fn() => $schema->table('guarded_child', static fn(Blueprint $table) => $table->dropCheck('parent_fk')))->toThrow(SchemaException::class)
        ->and(fn() => $schema->table('guarded_child', static fn(Blueprint $table) => $table->dropCheck('duplicate')))->toThrow(SchemaException::class)
        ->and(fn() => $schema->table('guarded_child', static fn(Blueprint $table) => $table->dropCheck('missing')))->toThrow(SchemaException::class)
        ->and(array_column($schema->inspectChecks('guarded_child'), 'name'))->toBe(['Duplicate', 'valid_quantity'])
        ->and(array_column($schema->inspectForeignKeyColumns('guarded_child'), 'name'))->toBe(['parent_fk'])
        ->and($connection->managedTransactionLevel())->toBe(0);

    $schema->table('guarded_child', static fn(Blueprint $table) => $table->dropCheck('VALID_QUANTITY'));
    expect(array_column($schema->inspectChecks('guarded_child'), 'name'))->toBe(['Duplicate']);
});

it('rolls back mixed SQLite ALTER commands when a typed constraint drop fails', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $connection->statement('CREATE TABLE guarded_mixed (id INTEGER CONSTRAINT positive CHECK (id > 0))');
    expect(fn() => $schema->table('guarded_mixed', static function (Blueprint $table): void {
        $table->integer('extra')->nullable();
        $table->dropCheck('positive');
        $table->dropForeign('missing_fk');
    }))->toThrow(SchemaException::class);
    expect($schema->hasColumn('guarded_mixed', 'extra'))->toBeFalse()
        ->and(array_column($schema->inspectChecks('guarded_mixed'), 'name'))->toBe(['positive'])
        ->and($connection->managedTransactionLevel())->toBe(0)
        ->and(fn(): bool => $connection->table('guarded_mixed')->insert(['id' => -1]))->toThrow(QueryException::class);
});

it('isolates a guarded SQLite constraint drop in an existing managed transaction', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $connection->statement('CREATE TABLE guarded_nested (id INTEGER CONSTRAINT positive CHECK (id > 0))');
    $connection->begin();
    try {
        expect($connection->table('guarded_nested')->insert(['id' => 1]))->toBeTrue();
        expect(fn() => $schema->table('guarded_nested', static function (Blueprint $table): void {
            $table->dropCheck('positive');
            $table->dropForeign('missing_fk');
        }))->toThrow(SchemaException::class);
        expect($connection->managedTransactionLevel())->toBe(1)
            ->and(array_column($schema->inspectChecks('guarded_nested'), 'name'))->toBe(['positive'])
            ->and($connection->table('guarded_nested')->count())->toBe(1);
        $schema->table('guarded_nested', static fn(Blueprint $table) => $table->dropCheck('positive'));
        expect($connection->managedTransactionLevel())->toBe(1)
            ->and($schema->inspectChecks('guarded_nested'))->toBe([]);
    } finally {
        $connection->rollbackTransaction();
    }
    expect(array_column($schema->inspectChecks('guarded_nested'), 'name'))->toBe(['positive'])
        ->and($connection->table('guarded_nested')->count())->toBe(0);
});

it('guards SQLite typed drops in the actual shadowing or qualified namespace', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $connection->getPdo()->exec("ATTACH DATABASE ':memory:' AS aux");
    $connection->statement('CREATE TABLE main.items (id INTEGER CONSTRAINT same_name CHECK (id > 0))');
    $connection->statement('CREATE TABLE aux.items (id INTEGER CONSTRAINT same_name CHECK (id > 1))');
    $connection->statement('CREATE TEMP TABLE items (id INTEGER CONSTRAINT same_name NOT NULL)');
    expect(fn() => $schema->table('items', static fn(Blueprint $table) => $table->dropCheck('same_name')))->toThrow(SchemaException::class)
        ->and($schema->inspectChecks('main.items'))->toHaveCount(1)
        ->and($schema->inspectChecks('aux.items'))->toHaveCount(1);
    $schema->table('aux.items', static fn(Blueprint $table) => $table->dropCheck('same_name'));
    expect($schema->inspectChecks('aux.items'))->toBe([])
        ->and($schema->inspectChecks('main.items'))->toHaveCount(1)
        ->and($schema->inspectColumns('items')[0]['declaredNotNull'])->toBeTrue();
});

it('cannot apply a SQLite constraint proof from a stale WAL schema snapshot', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'dblayer-guard-');
    expect($file)->not->toBeFalse();
    DB::purge();
    DB::addConnection(['driver' => 'sqlite', 'database' => $file]);
    $connection = DB::connection();
    $schema = new SchemaManager($connection);
    try {
        $writer = $connection->getPdo();
        expect(strtolower((string) schemaNativeScalar($writer, 'PRAGMA journal_mode = WAL')))->toBe('wal');
        $writer->exec('PRAGMA busy_timeout = 0');
        $connection->statement('CREATE TABLE stale_parent (id INTEGER PRIMARY KEY)');
        $connection->statement('CREATE TABLE stale_child (id INTEGER CONSTRAINT target_kind CHECK (id > 0))');
        $other = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $other->exec('PRAGMA busy_timeout = 0');

        $connection->begin();
        try {
            expect(array_column($schema->inspectChecks('stale_child'), 'name'))->toBe(['target_kind']);
            $other->beginTransaction();
            $other->exec('DROP TABLE stale_child');
            $other->exec('CREATE TABLE stale_child (id INTEGER CONSTRAINT target_kind REFERENCES stale_parent(id))');
            $other->commit();

            expect(fn() => $schema->table('stale_child', static fn(Blueprint $table) => $table->dropCheck('target_kind')))->toThrow(ConnectionException::class)
                ->and($connection->managedTransactionLevel())->toBe(1);
        } finally {
            $connection->rollbackTransaction();
        }
        expect($schema->inspectChecks('stale_child'))->toBe([])
            ->and(array_column($schema->inspectForeignKeyColumns('stale_child'), 'name'))->toBe(['target_kind']);
    } finally {
        DB::purge();
        unlink($file);
    }
});

it('restores the managed SQLite level when another reader blocks a guarded ALTER commit', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'dblayer-commit-');
    expect($file)->not->toBeFalse();
    DB::purge();
    DB::addConnection(['driver' => 'sqlite', 'database' => $file]);
    $connection = DB::connection();
    $schema = new SchemaManager($connection);
    try {
        $writer = $connection->getPdo();
        expect(strtolower((string) schemaNativeScalar($writer, 'PRAGMA journal_mode = DELETE')))->toBe('delete');
        $writer->exec('PRAGMA busy_timeout = 0');
        $connection->statement('CREATE TABLE blocked_drop (id INTEGER CONSTRAINT positive CHECK (id > 0))');
        $reader = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $reader->beginTransaction();
        try {
            expect((int) schemaNativeScalar($reader, 'SELECT COUNT(*) FROM blocked_drop'))->toBe(0);
            try {
                $schema->table('blocked_drop', static fn(Blueprint $table) => $table->dropCheck('positive'));
                \PHPUnit\Framework\Assert::fail('Expected SQLite busy failure.');
            } catch (ConnectionException $failure) {
                expect($failure->nativeDriverCode())->toBe(5);
            } catch (PDOException $failure) {
                expect($failure->errorInfo[1] ?? null)->toBe(5);
            }
            expect($connection->managedTransactionLevel())->toBe(0)
                ->and($writer->inTransaction())->toBeFalse();
        } finally {
            $reader->rollBack();
        }
        expect(array_column($schema->inspectChecks('blocked_drop'), 'name'))->toBe(['positive']);
    } finally {
        DB::purge();
        unlink($file);
    }
});

it('does not execute or clean up a guarded SQLite drop on a replacement managed frame', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $connection->statement('CREATE TABLE guarded_frame (id INTEGER CONSTRAINT positive CHECK (id > 0))');
    $replaced = false;
    $listener = static function (QueryExecuting $event) use ($connection, &$replaced): void {
        if ($event->connection === $connection && !$replaced && str_contains(strtolower($event->sql), 'drop constraint')) {
            $replaced = true;
            $connection->commitTransaction();
            $connection->begin();
        }
    };
    Events::listen('db.query.executing', $listener);

    try {
        expect(fn() => $schema->table('guarded_frame', static fn(Blueprint $table) => $table->dropCheck('positive')))
            ->toThrow(MigrationException::class);
        expect($replaced)->toBeTrue()
            ->and($connection->managedTransactionLevel())->toBe(1)
            ->and(array_column($schema->inspectChecks('guarded_frame'), 'name'))->toBe(['positive']);
    } finally {
        Events::forget('db.query.executing', $listener);
        if ($connection->managedTransactionLevel() > 0) {
            $connection->rollbackTransaction();
        }
    }
});

it('rejects guarded SQLite drops inside a caller-owned native transaction', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $connection->statement('CREATE TABLE native_owner (id INTEGER CONSTRAINT positive CHECK (id > 0))');
    $pdo = $connection->getPdo();
    $pdo->beginTransaction();
    try {
        expect(fn() => $schema->table('native_owner', static fn(Blueprint $table) => $table->dropCheck('positive')))->toThrow(SchemaException::class)
            ->and($pdo->inTransaction())->toBeTrue()
            ->and($schema->inspectChecks('native_owner'))->toHaveCount(1);
    } finally {
        $pdo->rollBack();
    }
});

it('drops a named SQLite foreign key without rebuilding the table', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $schema->create('parents', static fn(Blueprint $table) => $table->integer('id')->primary());
    $schema->create('children', static function (Blueprint $table): void {
        $table->integer('id')->primary();
        $table->integer('parent_id');
        $table->integer('quantity');
        $table->foreign('parent_id', 'child_parent')->references('id')->on('parents');
        $table->check('child_quantity', CheckPredicate::compare('quantity', '>=', 0));
        $table->index('parent_id', 'child_parent_index');
    });
    expect($connection->table('parents')->insert(['id' => 1]))->toBeTrue()
        ->and($connection->table('children')->insert(['id' => 1, 'parent_id' => 1, 'quantity' => 1]))->toBeTrue()
        ->and(fn(): bool => $connection->table('children')->insert(['id' => 2, 'parent_id' => 2, 'quantity' => 1]))
        ->toThrow(QueryException::class);

    expect(array_column($schema->inspectForeignKeyColumns('children'), 'name'))->toBe(['child_parent']);

    $schema->table('children', static fn(Blueprint $table) => $table->dropForeign('child_parent'));
    expect($schema->inspectForeignKeyColumns('children'))->toBe([]);

    expect($connection->table('children')->insert(['id' => 2, 'parent_id' => 2, 'quantity' => 1]))->toBeTrue()
        ->and(fn(): bool => $connection->table('children')->insert(['id' => 3, 'parent_id' => 2, 'quantity' => -1]))
        ->toThrow(QueryException::class);
    expect($connection->table('children')->count())->toBe(2)
        ->and($connection->select("SELECT name FROM sqlite_master WHERE type = 'index' AND name = 'child_parent_index'"))
        ->toHaveCount(1);
});

it('correlates SQLite named foreign keys without assuming native declaration order', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $connection->statement('CREATE TABLE parent_a (id INTEGER PRIMARY KEY)');
    $connection->statement('CREATE TABLE parent_b (id INTEGER PRIMARY KEY)');
    $connection->statement(<<<'SQL'
        CREATE TABLE native_names (
            a INTEGER CONSTRAINT "inline name" REFERENCES parent_a(id),
            b INTEGER,
            c INTEGER REFERENCES parent_a,
            CONSTRAINT table_name FOREIGN KEY (b) REFERENCES parent_b(id),
            CONSTRAINT duplicate_one FOREIGN KEY (c) REFERENCES parent_a(id)
        )
        SQL);
    $members = $schema->inspectForeignKeyColumns('native_names');
    $names = [];
    foreach ($members as $member) {
        $names[$member['column']][] = $member['name'];
    }
    expect($names['a'])->toBe(['inline name'])
        ->and($names['b'])->toBe(['table_name'])
        ->and($names['c'])->toBe([null, null]);
});

it('enforces composite foreign keys and confines native cascades to the owning tenant', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'composite_foreign');
    $connection = DB::connection('composite_foreign');

    $schema = new SchemaManager($connection);
    $parent = dblayerTable('composite_parent');
    $child = dblayerTable('composite_child');

    try {
        $schema->create($parent, static function (Blueprint $table): void {
            $table->integer('tenant_id');
            $table->integer('order_id');
            $table->primary(['tenant_id', 'order_id']);
        });
        $schema->create($child, static function (Blueprint $table) use ($parent): void {
            $table->integer('id')->primary();
            $table->integer('tenant_id');
            $table->integer('order_id');
            $table->foreign(['tenant_id', 'order_id'])->references(['tenant_id', 'order_id'])
                ->on($parent)->onDelete('cascade')->onUpdate('cascade');
        });

        $members = $schema->inspectForeignKeyColumns($child);
        expect(array_column($members, 'column'))->toBe(['tenant_id', 'order_id'])
            ->and(array_column($members, 'referencedColumn'))->toBe(['tenant_id', 'order_id'])
            ->and(array_column($members, 'referencedTable'))->toBe([$parent, $parent])
            ->and(array_column($members, 'ordinal'))->toBe([1, 2])
            ->and(array_column($members, 'onDelete'))->toBe(['CASCADE', 'CASCADE'])
            ->and(array_column($members, 'onUpdate'))->toBe(['CASCADE', 'CASCADE'])
            ->and($members[0]['id'])->toBe($members[1]['id'])
            ->and($members[0]['validated'])->toBe(in_array($driver, ['pgsql', 'mssql'], true) ? true : null)
            ->and($schema->inspectForeignKeyColumns($parent))->toBe([]);

        $expected = [
            'columns' => ['tenant_id', 'order_id'],
            'referencedColumns' => ['tenant_id', 'order_id'],
            'referencedNamespace' => $schema->inspectColumns($parent)[0]['namespace'],
            'referencedTable' => $parent,
            'onUpdate' => 'CASCADE',
            'onDelete' => 'CASCADE',
        ];
        expect($schema->compareForeignKeyColumns($child, $expected))->toBe([])
            ->and($schema->compareForeignKeyColumns($child, array_replace($expected, ['referencedColumns' => ['order_id', 'tenant_id']])))->toBe([
                ['attribute' => 'referencedColumn', 'expected' => ['order_id', 'tenant_id'], 'actual' => ['tenant_id', 'order_id']],
            ])
            ->and($schema->compareForeignKeyColumns($child, array_replace($expected, ['onDelete' => 'RESTRICT'])))->toBe([
                ['attribute' => 'onDelete', 'expected' => ['RESTRICT', 'RESTRICT'], 'actual' => ['CASCADE', 'CASCADE']],
            ])
            ->and($schema->compareForeignKeyColumns($parent, $expected))->toBe([
                ['attribute' => 'columns', 'expected' => ['tenant_id', 'order_id'], 'actual' => null],
            ])
            ->and($schema->compareForeignKeyColumns($child, $expected + ['validated' => true]))->toBe(
                in_array($driver, ['pgsql', 'mssql'], true) ? [] : [
                    ['attribute' => 'validated', 'expected' => [true, true], 'actual' => [null, null]],
                ],
            );

        expect($connection->table($parent)->insert([
            ['tenant_id' => 1, 'order_id' => 7],
            ['tenant_id' => 2, 'order_id' => 7],
        ]))->toBeTrue()
            ->and($connection->table($child)->insert([
                ['id' => 1, 'tenant_id' => 1, 'order_id' => 7],
                ['id' => 2, 'tenant_id' => 2, 'order_id' => 7],
            ]))->toBeTrue();

        expect(fn(): bool => $connection->table($child)->insert(['id' => 3, 'tenant_id' => 3, 'order_id' => 7]))
            ->toThrow(QueryException::class)
            ->and(fn(): bool => $connection->table($parent)->insert(['tenant_id' => 1, 'order_id' => 7]))
            ->toThrow(QueryException::class);

        expect($connection->table($parent)->where('tenant_id', 1)->where('order_id', 7)->update(['order_id' => 8]))
            ->toBe(1)
            ->and(array_map(dblayerTestInt(...), $connection->table($child)->orderBy('id')->pluck('order_id')))
            ->toBe([8, 7])
            ->and($connection->table($parent)->where('tenant_id', 1)->delete())->toBe(1)
            ->and(array_map(dblayerTestInt(...), $connection->table($child)->pluck('id')))->toBe([2])
            ->and($connection->table($parent)->count())->toBe(1);
    } finally {
        $schema->dropIfExists($child);
        $schema->dropIfExists($parent);
    }
})->with('dblayer_drivers');

it('inspects SQLite native index collation and ordering without changing structural metadata', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $connection->statement('CREATE TABLE semantic_keys (id INTEGER PRIMARY KEY, label TEXT COLLATE NOCASE)');
    $connection->statement('CREATE UNIQUE INDEX semantic_label ON semantic_keys (label COLLATE BINARY DESC)');
    $connection->statement('CREATE INDEX semantic_expression ON semantic_keys (lower(label)) WHERE label IS NOT NULL');

    $members = $schema->inspectIndexSemantics('semantic_keys');
    expect($members)->toHaveCount(2)
        ->and($members[0]['column'])->toBeNull()
        ->and($members[0]['partial'])->toBeTrue()
        ->and($members[1]['column'])->toBe('label')
        ->and($members[1]['collation'])->toBe('BINARY')
        ->and($members[1]['columnCollation'])->toBe('NOCASE')
        ->and($members[1]['descending'])->toBeTrue()
        ->and($members[1]['origin'])->toBe('c')
        ->and($members[1]['unique'])->toBeTrue()
        ->and(array_column($members, 'primary'))->toBe([false, false])
        ->and($schema->inspectPrimaryKeyColumns('semantic_keys'))->toBe(['id'])
        ->and(array_map(static fn(array $member): array => array_intersect_key($member, array_flip([
            'index', 'ordinal', 'column', 'unique', 'primary', 'included', 'partial', 'usable', 'prefixLength',
        ])), $members))->toBe($schema->inspectIndexColumns('semantic_keys'));
    $overridden = $schema->compareIndexSemantics('semantic_keys', 'semantic_label', ['label'], true);
    expect($overridden['status'])->toBe('mismatch')
        ->and(array_column($overridden['differences'], 'attribute'))->toContain('collationMatchesColumn', 'descending');
    $expression = $schema->compareIndexSemantics('semantic_keys', 'semantic_expression', ['label']);
    expect($expression['status'])->toBe('mismatch')
        ->and(array_column($expression['differences'], 'attribute'))->toContain('columns', 'partial');
});

it('reads native index method, direction, uniqueness and column collation across engines', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'semantic_index');
    $connection = DB::connection('semantic_index');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('semantic_index');
    $index = dblayerTable('semantic_unique');

    try {
        $schema->create($name, static function (Blueprint $table) use ($index): void {
            $table->integer('id');
            $table->string('label', 32)->nullable();
            $table->unique(['label', 'id'], $index);
        });

        $members = array_values(array_filter(
            $schema->inspectIndexSemantics($name),
            static fn(array $member): bool => $member['index'] === $index,
        ));
        expect(array_column($members, 'column'))->toBe(['label', 'id'])
            ->and(array_column($members, 'descending'))->toBe([false, false])
            ->and(array_column($members, 'unique'))->toBe([true, true])
            ->and(array_column($members, 'nullsNotDistinct'))->toBe([$driver === 'mssql', $driver === 'mssql']);
        expect($members[0]['method'])->toBe(match ($driver) {
            'mysql', 'mariadb' => 'BTREE',
            'mssql' => 'NONCLUSTERED',
            default => 'btree',
        })->and($members[0]['collation'])->not->toBeNull();
        if ($driver === 'pgsql') {
            expect($members[0]['operatorClass'])->not->toBeNull()
                ->and($members[0]['operatorClassNamespace'])->toBe('pg_catalog')
                ->and($members[0]['defaultOperatorClass'])->toBeTrue()
                ->and($members[0]['nullsFirst'])->toBeFalse();
        }
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            expect($members[0]['visible'])->toBeTrue();
        }
        if ($driver === 'mssql') {
            expect($members[0]['ignoreDuplicateKey'])->toBeFalse();
        }
    } finally {
        $schema->dropIfExists($name);
    }
})->with('dblayer_drivers');

it('distinguishes SQLite rowid aliases, physical primary keys and absent primary keys', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $connection->statement('CREATE TABLE rowid_semantic (id INTEGER PRIMARY KEY)');
    $connection->statement('CREATE TABLE indexed_semantic (id INTEGER PRIMARY KEY DESC)');
    $connection->statement('CREATE TABLE composite_semantic (a TEXT COLLATE NOCASE, b INTEGER, PRIMARY KEY (a, b)) WITHOUT ROWID');
    $connection->statement('CREATE TABLE absent_semantic (id INTEGER)');

    expect($schema->inspectPrimaryKeySemantics('rowid_semantic'))->toBe([
        'columns' => ['id'], 'implicitRowid' => true, 'members' => [],
    ])->and($schema->inspectPrimaryKeySemantics('absent_semantic'))->toBe([
        'columns' => [], 'implicitRowid' => false, 'members' => [],
    ]);
    $indexed = $schema->inspectPrimaryKeySemantics('indexed_semantic');
    expect($indexed['columns'])->toBe(['id'])
        ->and($indexed['implicitRowid'])->toBeFalse()
        ->and($indexed['members'][0]['descending'])->toBeTrue();
    $composite = $schema->inspectPrimaryKeySemantics('composite_semantic');
    expect($composite['columns'])->toBe(['a', 'b'])
        ->and($composite['implicitRowid'])->toBeFalse()
        ->and(array_column($composite['members'], 'columnCollation'))->toBe(['NOCASE', 'BINARY'])
        ->and(array_column($composite['members'], 'collation'))->toBe(['NOCASE', 'BINARY']);
    expect($schema->comparePrimaryKeySemantics('rowid_semantic', ['id']))->toBe(['status' => 'equivalent', 'differences' => []])
        ->and($schema->comparePrimaryKeySemantics('composite_semantic', ['a', 'b']))->toBe(['status' => 'equivalent', 'differences' => []])
        ->and($schema->comparePrimaryKeySemantics('indexed_semantic', ['id'])['status'])->toBe('mismatch')
        ->and($schema->comparePrimaryKeySemantics('absent_semantic', ['id'])['status'])->toBe('mismatch');
});

it('reads SQLite semantic evidence from the qualified prefixed table', function (): void {
    DB::purge();
    DB::addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'app_']);
    $connection = DB::connection();
    $writer = $connection->getPdo();
    $writer->exec("ATTACH DATABASE ':memory:' AS aux");
    $writer->exec('CREATE TABLE main.app_items (id INTEGER PRIMARY KEY, label TEXT COLLATE NOCASE)');
    $writer->exec('CREATE TABLE aux.app_items (id TEXT PRIMARY KEY, label TEXT)');
    $writer->exec('CREATE INDEX main.same_index ON app_items (label)');
    $writer->exec('CREATE INDEX aux.same_index ON app_items (label DESC)');
    $schema = new SchemaManager($connection);

    expect($schema->inspectIndexSemantics('items')[0]['collation'])->toBe('NOCASE')
        ->and($schema->inspectPrimaryKeySemantics('main.app_items')['implicitRowid'])->toBeTrue()
        ->and($schema->inspectPrimaryKeySemantics('aux.app_items')['implicitRowid'])->toBeFalse();
    $aux = array_values(array_filter($schema->inspectIndexSemantics('aux.app_items'), static fn(array $member): bool => $member['index'] === 'same_index'));
    expect($aux)->toHaveCount(1)
        ->and($aux[0]['collation'])->toBe('BINARY')
        ->and($aux[0]['descending'])->toBeTrue();
    expect($schema->compareIndexSemantics('items', 'same_index', ['label'])['status'])->toBe('equivalent')
        ->and($schema->compareIndexSemantics('aux.app_items', 'same_index', ['label'])['status'])->toBe('mismatch');
    $nullablePrimary = $schema->comparePrimaryKeySemantics('aux.app_items', ['id']);
    expect($nullablePrimary['status'])->toBe('mismatch')
        ->and(array_column($nullablePrimary['differences'], 'attribute'))->toContain('columnNotNull');
});

it('distinguishes MySQL-family index visibility, direction and prefix length', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'semantic_visibility');
    $connection = DB::connection('semantic_visibility');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('semantic_visibility');
    $index = dblayerTable('semantic_prefix');
    $writer = $connection->getPdo();

    try {
        $schema->create($name, static function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->string('label', 32);
        });
        $writer->exec("CREATE INDEX $index ON $name (label(5) DESC)");
        $writer->exec("ALTER TABLE $name ALTER INDEX $index " . ($driver === 'mysql' ? 'INVISIBLE' : 'IGNORED'));

        $members = array_values(array_filter(
            $schema->inspectIndexSemantics($name),
            static fn(array $member): bool => $member['index'] === $index,
        ));
        expect($members)->toHaveCount(1)
            ->and($members[0]['visible'])->toBeFalse()
            ->and($members[0]['descending'])->toBeTrue()
            ->and($members[0]['prefixLength'])->toBe(5)
            ->and($members[0]['unique'])->toBeFalse();
        $comparison = $schema->compareIndexSemantics($name, $index, ['label']);
        expect($comparison['status'])->toBe('mismatch')
            ->and(array_column($comparison['differences'], 'attribute'))->toContain('visible', 'descending', 'prefixLength');
    } finally {
        $schema->dropIfExists($name);
    }
})->with(['mysql', 'mariadb']);

it('distinguishes PostgreSQL collation overrides, nondefault operator classes, NULL policy and included columns', function (): void {
    dblayerAddConnectionForDriver('pgsql', 'semantic_pgsql');
    $connection = DB::connection('semantic_pgsql');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('semantic_pgsql');
    $index = dblayerTable('semantic_pg_index');
    $deferred = dblayerTable('semantic_pg_deferred');
    $writer = $connection->getPdo();

    try {
        $writer->exec("CREATE TABLE $name (id INTEGER PRIMARY KEY, label VARCHAR(32), deferred_id INTEGER)");
        $writer->exec('CREATE UNIQUE INDEX ' . $index . ' ON ' . $name . ' (label COLLATE "C" varchar_pattern_ops DESC NULLS LAST) INCLUDE (id) NULLS NOT DISTINCT');
        $writer->exec("ALTER TABLE $name ADD CONSTRAINT $deferred UNIQUE (deferred_id) DEFERRABLE INITIALLY DEFERRED");

        $members = $schema->inspectIndexSemantics($name);
        $keys = array_values(array_filter($members, static fn(array $member): bool => $member['index'] === $index));
        $deferredKeys = array_values(array_filter($members, static fn(array $member): bool => $member['index'] === $deferred));
        expect($keys)->toHaveCount(2)
            ->and($keys[0]['collation'])->toBe('C')
            ->and($keys[0]['collationNamespace'])->toBe('pg_catalog')
            ->and($keys[0]['operatorClass'])->toBe('varchar_pattern_ops')
            ->and($keys[0]['defaultOperatorClass'])->toBeFalse()
            ->and($keys[0]['descending'])->toBeTrue()
            ->and($keys[0]['nullsFirst'])->toBeFalse()
            ->and($keys[0]['nullsNotDistinct'])->toBeTrue()
            ->and($keys[1]['included'])->toBeTrue()
            ->and($keys[1]['operatorClass'])->toBeNull()
            ->and($keys[1]['descending'])->toBeNull()
            ->and($deferredKeys)->toHaveCount(1)
            ->and($deferredKeys[0]['immediate'])->toBeFalse();
        $comparison = $schema->compareIndexSemantics($name, $index, ['label'], true);
        expect($comparison['status'])->toBe('mismatch')
            ->and(array_column($comparison['differences'], 'attribute'))->toContain('collationMatchesColumn', 'defaultOperatorClass', 'descending', 'nullsNotDistinct', 'included');
        $deferredComparison = $schema->compareIndexSemantics($name, $deferred, ['deferred_id'], true);
        expect($deferredComparison['status'])->toBe('mismatch')
            ->and(array_column($deferredComparison['differences'], 'attribute'))->toContain('immediate');
    } finally {
        $schema->dropIfExists($name);
    }
});

it('distinguishes SQL Server duplicate-key policy and disabled indexes', function (): void {
    dblayerAddConnectionForDriver('mssql', 'semantic_mssql');
    $connection = DB::connection('semantic_mssql');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('semantic_mssql');
    $index = dblayerTable('semantic_ms_index');
    $writer = $connection->getPdo();

    try {
        $schema->create($name, static function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->string('label', 32)->nullable();
        });
        $writer->exec("CREATE UNIQUE NONCLUSTERED INDEX $index ON $name (label DESC) WITH (IGNORE_DUP_KEY = ON)");
        $members = array_values(array_filter(
            $schema->inspectIndexSemantics($name),
            static fn(array $member): bool => $member['index'] === $index,
        ));
        expect($members)->toHaveCount(1)
            ->and($members[0]['ignoreDuplicateKey'])->toBeTrue()
            ->and($members[0]['descending'])->toBeTrue()
            ->and($members[0]['usable'])->toBeTrue();

        $comparison = $schema->compareIndexSemantics($name, $index, ['label'], true);
        expect($comparison['status'])->toBe('mismatch')
            ->and(array_column($comparison['differences'], 'attribute'))->toContain('ignoreDuplicateKey', 'descending');

        $writer->exec("ALTER INDEX $index ON $name DISABLE");
        $disabled = array_values(array_filter(
            $schema->inspectIndexSemantics($name),
            static fn(array $member): bool => $member['index'] === $index,
        ));
        expect($disabled)->toHaveCount(1)
            ->and($disabled[0]['usable'])->toBeFalse();
        $disabledComparison = $schema->compareIndexSemantics($name, $index, ['label'], true);
        expect($disabledComparison['status'])->toBe('mismatch')
            ->and(array_column($disabledComparison['differences'], 'attribute'))->toContain('usable');
    } finally {
        $schema->dropIfExists($name);
    }
});

it('certifies ordinary declared simple keys and rejects mismatches across native engines', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'semantic_compare');
    $connection = DB::connection('semantic_compare');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('semantic_compare');
    $unique = dblayerTable('semantic_cmp_unique');
    $index = dblayerTable('semantic_cmp_index');

    try {
        $schema->create($name, static function (Blueprint $table) use ($unique, $index): void {
            $table->integer('first_id');
            $table->integer('second_id');
            $table->string('label', 32)->nullable();
            $table->primary(['first_id', 'second_id']);
            $table->unique(['label', 'second_id'], $unique);
            $table->index('second_id', $index);
        });
        $equivalent = ['status' => 'equivalent', 'differences' => []];
        expect($schema->compareIndexSemantics($name, $unique, ['label', 'second_id'], true))->toBe($equivalent)
            ->and($schema->compareIndexSemantics($name, $index, ['second_id']))->toBe($equivalent)
            ->and($schema->comparePrimaryKeySemantics($name, ['first_id', 'second_id']))->toBe($equivalent)
            ->and($schema->compareIndexSemantics($name, $unique, ['second_id', 'label'], true)['status'])->toBe('mismatch')
            ->and($schema->compareIndexSemantics($name, $unique, ['label', 'second_id'])['status'])->toBe('mismatch')
            ->and($schema->compareIndexSemantics($name, 'absent_index', ['label'])['status'])->toBe('mismatch')
            ->and($schema->comparePrimaryKeySemantics($name, ['second_id', 'first_id'])['status'])->toBe('mismatch')
            ->and(fn(): array => $schema->compareIndexSemantics($name, $index, []))->toThrow(SchemaException::class)
            ->and(fn(): array => $schema->comparePrimaryKeySemantics($name, ['first_id', 'first_id']))->toThrow(SchemaException::class);
    } finally {
        $schema->dropIfExists($name);
    }
})->with('dblayer_drivers');

it('refuses MySQL-family unique-key certification when writer uniqueness checks are disabled', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'semantic_unique_checks');
    $connection = DB::connection('semantic_unique_checks');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('semantic_unique_checks');
    $index = dblayerTable('semantic_checked');
    $writer = $connection->getPdo();

    try {
        $schema->create($name, static function (Blueprint $table) use ($index): void {
            $table->integer('id');
            $table->unique('id', $index);
        });
        $writer->exec('SET SESSION unique_checks = 0');
        $comparison = $schema->compareIndexSemantics($name, $index, ['id'], true);
        expect($comparison['status'])->toBe('mismatch')
            ->and(array_column($comparison['differences'], 'attribute'))->toContain('uniqueChecks');
    } finally {
        $writer->exec('SET SESSION unique_checks = 1');
        $schema->dropIfExists($name);
    }
})->with(['mysql', 'mariadb']);

it('certifies the complete compiled SQLite CHECK inventory including implicit bounded binary and enum constraints', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $definition = static function (Blueprint $table): void {
        $table->integer('id')->primary();
        $table->binary('payload', 16)->nullable();
        $table->binary('unbounded')->nullable();
        $table->enum('state', ['active)', "it's ok"])->nullable();
        $table->integer('size')->nullable();
        $table->float('ratio');
        $table->string('description')->default('CHECK (ignored)');
        $table->check('payload_size', CheckPredicate::byteLengthEquals('payload', 'size'));
        $table->check('valid_size', CheckPredicate::anyOf(
            CheckPredicate::isNull('size'),
            CheckPredicate::allOf(
                CheckPredicate::compare('size', '>=', 0),
                CheckPredicate::negate(CheckPredicate::in('size', [99, 100])),
            ),
        ));
        $table->check('ratio_min', CheckPredicate::compare('ratio', '>=', 1.000000000000001));
        $table->check('description_valid', CheckPredicate::compare('description', '<>', "don't"));
    };
    $schema->create('exact_checks', $definition);
    $expected = ['status' => 'equivalent', 'differences' => []];
    $checks = $schema->inspectChecks('exact_checks');
    expect(array_column($checks, 'name'))->toBe([null, null, 'payload_size', 'valid_size', 'ratio_min', 'description_valid'])
        ->and($checks[0]['expression'])->toContain("typeof(", "'blob'", '16')
        ->and($checks[1]['expression'])->toContain("'active)'", "'it''s ok'")
        ->and($schema->compareCheckSemantics('exact_checks', $definition))->toBe($expected)
        ->and($connection->table('exact_checks')->count())->toBe(0);

    $writer = $connection->getPdo();
    $writer->exec('PRAGMA ignore_check_constraints = ON');
    try {
        expect($schema->compareCheckSemantics('exact_checks', $definition))->toBe([
            'status' => 'mismatch',
            'differences' => [[
                'attribute' => 'checkConstraints', 'name' => null, 'reason' => 'mismatch', 'expected' => true, 'actual' => false,
            ]],
        ]);
    } finally {
        $writer->exec('PRAGMA ignore_check_constraints = OFF');
    }
    expect($schema->compareCheckSemantics('exact_checks', $definition))->toBe($expected);
});

it('detects altered explicit and implicit SQLite CHECKs and rejects ambiguous or missing native evidence', function (): void {
    $connection = schemaTestConnection();
    $schema = new SchemaManager($connection);
    $expected = static function (Blueprint $table): void {
        $table->binary('payload', 16);
        $table->integer('id');
        $table->check('positive', CheckPredicate::compare('id', '>', 0));
    };
    $schema->create('altered_checks', static function (Blueprint $table): void {
        $table->binary('payload', 32);
        $table->integer('id');
        $table->check('positive', CheckPredicate::compare('id', '>=', 0));
        $table->check('extra', CheckPredicate::compare('id', '<', 100));
    });
    $drift = $schema->compareCheckSemantics('altered_checks', $expected);
    expect($drift['status'])->toBe('mismatch')
        ->and(array_column($drift['differences'], 'attribute'))->toContain('missing', 'unexpected', 'expression');

    $connection->getPdo()->exec('CREATE TABLE duplicate_checks (id INTEGER, CONSTRAINT positive CHECK ("id" > 0), CONSTRAINT positive CHECK ("id" > 0))');
    $one = static function (Blueprint $table): void {
        $table->integer('id');
        $table->check('positive', CheckPredicate::compare('id', '>', 0));
    };
    expect($schema->compareCheckSemantics('duplicate_checks', $one)['status'])->toBe('unsupported')
        ->and($schema->compareCheckSemantics('missing_table', $one)['status'])->toBe('unsupported');
    $schema->create('missing_binding', static fn(Blueprint $table) => $table->integer('other'));
    expect(array_column($schema->compareCheckSemantics('missing_binding', $one)['differences'], 'attribute'))->toContain('columnBinding', 'missing');
});

it('isolates SQLite CHECK semantic verification by namespace and prefix', function (): void {
    DB::purge();
    DB::addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'app_']);
    $connection = DB::connection();
    $schema = new SchemaManager($connection);
    $writer = $connection->getPdo();
    $writer->exec("ATTACH DATABASE ':memory:' AS aux");
    $definition = static function (Blueprint $table): void {
        $table->integer('quantity');
        $table->check('positive', CheckPredicate::compare('quantity', '>', 0));
    };
    $schema->create('items', $definition);
    $schema->create('aux.app_items', static function (Blueprint $table): void {
        $table->integer('quantity');
        $table->check('positive', CheckPredicate::compare('quantity', '>=', 0));
    });
    $writer->exec('CREATE TEMP TABLE app_items (quantity INTEGER)');
    expect($schema->compareCheckSemantics('items', $definition)['status'])->toBe('mismatch')
        ->and($schema->compareCheckSemantics('main.app_items', $definition)['status'])->toBe('equivalent')
        ->and($schema->compareCheckSemantics('aux.app_items', $definition)['status'])->toBe('mismatch');
});

it('certifies supported network CHECK declarations and detects native drift', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'network_check_semantic');
    $connection = DB::connection('network_check_semantic');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('network_check_semantic');
    $check = dblayerTable('network_positive');
    $definition = static function (Blueprint $table) use ($check): void {
        $table->integer('quantity')->nullable();
        $table->integer('minimum');
        $table->check($check, CheckPredicate::anyOf(
            CheckPredicate::isNull('quantity'),
            CheckPredicate::allOf(
                CheckPredicate::compare('quantity', '>', 0),
                CheckPredicate::compareColumns('quantity', '>=', 'minimum'),
            ),
        ));
    };

    try {
        $schema->create($name, $definition);
        expect($schema->compareCheckSemantics($name, $definition))->toBe(['status' => 'equivalent', 'differences' => []])
            ->and($connection->table($name)->count())->toBe(0);
        $altered = $schema->compareCheckSemantics($name, static function (Blueprint $table) use ($check): void {
            $table->integer('quantity')->nullable();
            $table->integer('minimum');
            $table->check($check, CheckPredicate::compare('quantity', '>=', 0));
        });
        expect($altered['status'])->toBe('mismatch')
            ->and(array_column($altered['differences'], 'attribute'))->toContain('expression');
        expect($schema->compareCheckSemantics($name, static function (Blueprint $table): void {
            $table->integer('quantity');
            $table->integer('minimum');
        })['status'])->toBe('mismatch');
    } finally {
        $schema->dropIfExists($name);
    }
})->with(['mysql', 'mariadb', 'pgsql', 'mssql']);

it('certifies compiler and engine generated network binary and JSON CHECKs', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'network_implicit_check');
    $connection = DB::connection('network_implicit_check');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('network_implicit_check');
    $definition = static function (Blueprint $table): void {
        $table->binary('payload', 16)->nullable();
        $table->json('document')->nullable();
    };

    try {
        $schema->create($name, $definition);
        expect($schema->compareCheckSemantics($name, $definition))->toBe(['status' => 'equivalent', 'differences' => []]);
        $missing = $schema->compareCheckSemantics($name, static function (Blueprint $table): void {
            $table->binary('payload')->nullable();
            $table->text('document')->nullable();
        });
        expect($missing['status'])->toBe('mismatch')
            ->and(array_column($missing['differences'], 'attribute'))->toContain('unexpected');
    } finally {
        $schema->dropIfExists($name);
    }
})->with(['mariadb', 'pgsql']);

it('rejects disabled or unvalidated native network CHECK declarations', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'network_disabled_check');
    $connection = DB::connection('network_disabled_check');
    $schema = new SchemaManager($connection);
    $name = dblayerTable('network_disabled_check');
    $check = dblayerTable('network_enforced');
    $writer = $connection->getPdo();
    $definition = static function (Blueprint $table) use ($check): void {
        $table->integer('quantity');
        $table->check($check, CheckPredicate::compare('quantity', '>', 0));
    };

    try {
        $schema->create($name, $definition);
        $writer->exec(match ($driver) {
            'mysql' => "ALTER TABLE $name ALTER CHECK $check NOT ENFORCED",
            'mariadb' => 'SET SESSION check_constraint_checks = OFF',
            'pgsql' => "ALTER TABLE $name DROP CONSTRAINT $check, ADD CONSTRAINT $check CHECK (quantity > 0) NOT VALID",
            default => "ALTER TABLE $name NOCHECK CONSTRAINT $check",
        });
        $result = $schema->compareCheckSemantics($name, $definition);
        expect($result['status'])->toBe('mismatch')
            ->and(array_column($result['differences'], 'attribute'))->toContain($driver === 'pgsql' ? 'validated' : 'enabled');
    } finally {
        if ($driver === 'mariadb') {
            $writer->exec('SET SESSION check_constraint_checks = ON');
        }
        $schema->dropIfExists($name);
    }
})->with(['mysql', 'mariadb', 'pgsql', 'mssql']);
