<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\Lock\LockHandle;
use Infocyph\CacheLayer\Cache\Lock\LockProviderInterface;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Events\DatabaseEvents\QueryExecuting;
use Infocyph\DBLayer\Events\Events;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Exceptions\MigrationException;
use Infocyph\DBLayer\Migration\ConditionalMigration;
use Infocyph\DBLayer\Migration\Migration;
use Infocyph\DBLayer\Migration\MigrationContext;
use Infocyph\DBLayer\Migration\MigrationRepository;
use Infocyph\DBLayer\Migration\MigrationRunner;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \InvalidArgumentException
 */
function migrationEdgeConnection(string $name = 'default'): Connection
{
    DB::purge();
    DB::addConnection(['driver' => 'sqlite', 'database' => ':memory:'], $name);

    return DB::connection($name);
}

function migrationEdgeDefinition(
    string $id,
    Closure $up,
    ?Closure $down = null,
): Migration {
    return new class($id, $up, $down ?? static fn() => null) implements Migration {
        public function __construct(
            private readonly string $migrationId,
            private readonly Closure $apply,
            private readonly Closure $revert,
        ) {}

        #[\Override]
        public function down(SchemaManager $schema, MigrationContext $context): void
        {
            ($this->revert)($schema, $context);
        }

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
    };
}

function migrationEdgeCreateTable(string $id, string $table): Migration
{
    return migrationEdgeDefinition(
        $id,
        static fn(SchemaManager $schema) => $schema->create(
            $table,
            static fn(Blueprint $blueprint) => $blueprint->id(),
        ),
        static fn(SchemaManager $schema) => $schema->dropIfExists($table),
    );
}

it('reads migration ledger state from the writer independent of reader and fetch mode', function (): void {
    DB::purge();
    DB::addConnection([
        'driver' => 'sqlite',
        'database' => ':memory:',
        'sticky' => false,
        'read' => [['database' => ':memory:']],
    ], 'ledger_writer');
    $connection = DB::connection('ledger_writer');
    $connection->setFetchMode(PDO::FETCH_NUM);
    $migration = migrationEdgeCreateTable('20260729000000_writer_ledger', 'ledger_items');
    $runner = new MigrationRunner($connection, [$migration]);

    expect($runner->run())->toBe([$migration->id()])
        ->and($runner->status())->toBe([['id' => $migration->id(), 'applied' => true, 'batch' => 1]])
        ->and($runner->run())->toBe([])
        ->and($runner->rollback())->toBe([$migration->id()])
        ->and($connection->getFetchMode())->toBe(PDO::FETCH_NUM);
});

it('rejects replacement of the migration inventory writer before callbacks start', function (): void {
    $connection = migrationEdgeConnection();
    $schema = new SchemaManager($connection);
    $migration = migrationEdgeCreateTable('inventory_writer', 'inventory_writer_items');
    $runner = new MigrationRunner($connection, [$migration]);
    $schema->create('migrations', static function (Blueprint $table): void {
        $table->string('migration', 255)->primary();
        $table->integer('batch');
        $table->timestamp('applied_at')->useCurrent();
    });
    $original = $connection->getPdo();
    $listener = static function (QueryExecuting $event) use ($connection, $original): void {
        if ($event->connection === $connection && str_contains(strtolower($event->sql), 'max(batch)') && $connection->getPdo() === $original) {
            $connection->reconnect(true);
        }
    };
    Events::listen('db.query.executing', $listener);

    try {
        expect(fn(): array => $runner->run())->toThrow(ConnectionException::class, 'original real writer');
    } finally {
        Events::forget('db.query.executing', $listener);
    }
    expect($connection->getPdo())->not->toBe($original)
        ->and($schema->hasTable('inventory_writer_items'))->toBeFalse()
        ->and($schema->hasTable('migrations'))->toBeFalse();
});

it('rejects PostgreSQL migration search path drift before ledger finalization', function (): void {
    dblayerAddConnectionForDriver('pgsql', 'migration_namespace');
    $connection = DB::connection('migration_namespace');
    $schema = new SchemaManager($connection);
    $selected = dblayerTable('migration_scope_a');
    $outside = dblayerTable('migration_scope_b');
    $ledger = dblayerTable('scope_ledger');
    $items = dblayerTable('scope_items');

    try {
        $connection->statement('CREATE SCHEMA ' . $selected);
        $connection->statement('CREATE SCHEMA ' . $outside);
        foreach ([$selected, $outside] as $namespace) {
            $schema->create($namespace . '.' . $ledger, static function (Blueprint $table): void {
                $table->string('migration', 255)->primary();
                $table->integer('batch');
                $table->timestamp('applied_at')->useCurrent();
            });
        }
        $connection->statement('SET search_path TO ' . $selected);
        $migration = migrationEdgeDefinition('scope_drift', static function (SchemaManager $schema) use ($connection, $items, $outside): void {
            $schema->create($items, static fn(Blueprint $table) => $table->id());
            $connection->statement('SET search_path TO ' . $outside);
        });
        $runner = new MigrationRunner($connection, [$migration], table: $ledger);
        expect(fn(): array => $runner->run())->toThrow(MigrationException::class, 'original session namespace')
            ->and($schema->hasTable($selected . '.' . $items))->toBeFalse()
            ->and($connection->table($selected . '.' . $ledger)->count())->toBe(0)
            ->and($connection->table($outside . '.' . $ledger)->count())->toBe(0)
            ->and($connection->managedTransactionLevel())->toBe(0);
        expect($runner->status()[0]['applied'])->toBeFalse();
    } finally {
        $connection->statement('RESET search_path');
        $connection->statement('DROP SCHEMA IF EXISTS ' . $selected . ' CASCADE');
        $connection->statement('DROP SCHEMA IF EXISTS ' . $outside . ' CASCADE');
    }
});

it('rejects empty and duplicate migration identifiers', function (): void {
    $connection = migrationEdgeConnection();
    $empty = migrationEdgeDefinition('   ', static fn() => null);
    $first = migrationEdgeDefinition('20260729000000_duplicate', static fn() => null);
    $second = migrationEdgeDefinition('20260729000000_duplicate', static fn() => null);

    expect(fn() => new MigrationRunner($connection, [$empty]))
        ->toThrow(MigrationException::class, 'must not be empty')
        ->and(fn() => new MigrationRunner($connection, [$first, $second]))
        ->toThrow(MigrationException::class, 'Duplicate');
});

it('fails rollback and reset when an applied migration is absent from the manifest', function (): void {
    $connection = migrationEdgeConnection();
    $migration = migrationEdgeCreateTable('20260729000000_manifest_entry', 'manifest_items');
    (new MigrationRunner($connection, [$migration]))->run();
    $incomplete = new MigrationRunner($connection, []);

    expect(fn(): array => $incomplete->rollback())
        ->toThrow(MigrationException::class, 'not present')
        ->and(fn(): array => $incomplete->reset(true))
        ->toThrow(MigrationException::class, 'not present');
});

it('preflights the complete rollback manifest before mutating any applied migration', function (): void {
    $connection = migrationEdgeConnection();
    $first = migrationEdgeCreateTable('20260729000000_missing_first', 'missing_first_items');
    $second = migrationEdgeCreateTable('20260729000001_present_second', 'present_second_items');
    $complete = new MigrationRunner($connection, [$first, $second]);
    $complete->run();
    $incomplete = new MigrationRunner($connection, [$second]);
    $schema = new SchemaManager($connection);

    expect(fn(): array => $incomplete->reset(true))
        ->toThrow(MigrationException::class, 'not present')
        ->and($schema->hasTable('missing_first_items'))->toBeTrue()
        ->and($schema->hasTable('present_second_items'))->toBeTrue()
        ->and(array_column($complete->status(), 'applied'))->toBe([true, true]);
});

it('rolls back only the requested newest batches', function (): void {
    $connection = migrationEdgeConnection();
    $first = migrationEdgeCreateTable('20260729000000_first_batch', 'first_batch_items');
    $second = migrationEdgeCreateTable('20260729000001_second_batch', 'second_batch_items');
    $schema = new SchemaManager($connection);

    expect((new MigrationRunner($connection, [$first]))->run())->toBe([$first->id()]);

    $runner = new MigrationRunner($connection, [$first, $second]);

    expect($runner->run())->toBe([$second->id()])
        ->and($runner->rollback(0))->toBe([])
        ->and($runner->rollback(1))->toBe([$second->id()])
        ->and($schema->hasTable('first_batch_items'))->toBeTrue()
        ->and($schema->hasTable('second_batch_items'))->toBeFalse()
        ->and($runner->rollback(1))->toBe([$first->id()])
        ->and($schema->hasTable('first_batch_items'))->toBeFalse();
});

it('supports callable destructive authorization with the operation name', function (): void {
    $connection = migrationEdgeConnection();
    $migration = migrationEdgeCreateTable('20260729000000_authorized', 'authorized_items');
    $runner = new MigrationRunner($connection, [$migration]);
    $operations = [];

    $runner->run();

    expect($runner->reset(static function (string $operation) use (&$operations): bool {
        $operations[] = $operation;

        return true;
    }))->toBe([$migration->id()])
        ->and($runner->fresh(static function (string $operation) use (&$operations): bool {
            $operations[] = $operation;

            return true;
        }))->toBe([$migration->id()])
        ->and($operations)->toBe(['reset', 'fresh']);
});

it('rejects invalid migration lock timing', function (
    float $wait,
    float $lease,
): void {
    expect(fn() => new MigrationRunner(
        migrationEdgeConnection(),
        [],
        lockWaitSeconds: $wait,
        leaseSeconds: $lease,
    ))->toThrow(InvalidArgumentException::class);
})->with([
    'negative wait' => [-0.1, 30.0],
    'zero lease' => [0.0, 0.0],
    'negative lease' => [0.0, -1.0],
]);

it('keeps status read-only when no migration ledger exists', function (): void {
    $connection = migrationEdgeConnection();
    $runner = new MigrationRunner(
        $connection,
        [migrationEdgeCreateTable('20260729000000_pending', 'pending_items')],
    );

    expect($runner->status()[0])->toMatchArray([
        'applied' => false,
        'batch' => null,
    ])->and((new SchemaManager($connection))->hasTable('migrations'))->toBeFalse();
});

it('requires explicit approval before dropping all sqlite user tables', function (): void {
    $connection = migrationEdgeConnection();
    $schema = new SchemaManager($connection);
    $schema->create('first_drop_target', static fn(Blueprint $table) => $table->id());
    $schema->create('second_drop_target', static fn(Blueprint $table) => $table->id());

    expect(fn() => $schema->dropAllTables())
        ->toThrow(MigrationException::class, 'explicit authorization')
        ->and($schema->hasTable('first_drop_target'))->toBeTrue()
        ->and($schema->hasTable('second_drop_target'))->toBeTrue();

    $schema->dropAllTables(true);

    expect($schema->tables())->toBe([]);
});

it('rejects bulk resets on prefixed connections before touching any tables', function (): void {
    DB::purge();
    DB::addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'app_'], 'prefixed_reset');
    $connection = DB::connection('prefixed_reset');
    $schema = new SchemaManager($connection);
    $pdo = $connection->getPdo();
    $pdo->exec('CREATE TABLE app_items (id INTEGER)');
    $pdo->exec('CREATE TABLE other_items (id INTEGER)');

    expect(fn() => $schema->dropAllTables(true))
        ->toThrow(\Infocyph\DBLayer\Exceptions\SchemaException::class, 'unprefixed dedicated connection')
        ->and($schema->hasTable('main.app_items'))->toBeTrue()
        ->and($schema->hasTable('main.other_items'))->toBeTrue();
});

it('drops only main SQLite tables when temporary or attached names shadow them', function (): void {
    $connection = migrationEdgeConnection();
    $schema = new SchemaManager($connection);
    $pdo = $connection->getPdo();
    $pdo->exec("ATTACH DATABASE ':memory:' AS auxiliary");
    $pdo->exec('CREATE TABLE main.items (id INTEGER)');
    $pdo->exec('CREATE TEMP TABLE items (id INTEGER)');
    $pdo->exec('CREATE TABLE auxiliary.items (id INTEGER)');

    $schema->dropAllTables(true);

    expect($schema->hasTable('main.items'))->toBeFalse()
        ->and($schema->hasTable('temp.items'))->toBeTrue()
        ->and($schema->hasTable('auxiliary.items'))->toBeTrue();
});

it('preserves original SQLite foreign key enforcement across authorized resets', function (bool $enabled): void {
    $connection = migrationEdgeConnection();
    $schema = new SchemaManager($connection);
    $pdo = $connection->getPdo();
    $pdo->exec('PRAGMA foreign_keys = ' . ($enabled ? 'ON' : 'OFF'));
    $schema->create('reset_items', static fn(Blueprint $table) => $table->id());

    $schema->dropAllTables(true);

    expect($schema->hasTable('reset_items'))->toBeFalse()
        ->and($schema->inspectSessionIntegrity()['foreignKeyChecks'])->toBe($enabled);
})->with([true, false]);

it('rejects a bulk reset inside an active native transaction', function (): void {
    $connection = migrationEdgeConnection();
    $schema = new SchemaManager($connection);
    $schema->create('retained_items', static fn(Blueprint $table) => $table->id());
    $pdo = $connection->getPdo();
    $pdo->beginTransaction();

    try {
        expect(fn() => $schema->dropAllTables(true))
            ->toThrow(\Infocyph\DBLayer\Exceptions\SchemaException::class, 'active transaction')
            ->and($schema->hasTable('retained_items'))->toBeTrue()
            ->and($schema->inspectSessionIntegrity()['foreignKeyChecks'])->toBeTrue()
            ->and($pdo->inTransaction())->toBeTrue();
    } finally {
        $pdo->rollBack();
    }
});

it('restricts PostgreSQL bulk reset to its explicit group of tables', function (): void {
    $connection = new Connection(
        \Infocyph\DBLayer\Connection\ConnectionConfig::fromArray(dblayerRequireDriver('pgsql')),
        'restricted_reset',
    );
    $pdo = $connection->getPdo();
    $local = dblayerTable('reset_local');
    $external = dblayerTable('reset_external');
    $schema = new SchemaManager($connection);

    $pdo->exec("CREATE SCHEMA $local");
    $pdo->exec("CREATE SCHEMA $external");
    try {
        $pdo->exec("CREATE TABLE $local.parent (id INTEGER PRIMARY KEY)");
        $pdo->exec("CREATE TABLE $local.child (id INTEGER REFERENCES $local.parent(id))");
        $pdo->exec("CREATE TABLE $external.child (id INTEGER REFERENCES $local.parent(id))");
        $pdo->exec("SET search_path TO $local");
        expect(fn() => $schema->dropAllTables(true))
            ->toThrow(\Infocyph\DBLayer\Exceptions\ConnectionException::class)
            ->and($schema->hasTable("$local.parent"))->toBeTrue()
            ->and($schema->hasTable("$local.child"))->toBeTrue()
            ->and($schema->hasTable("$external.child"))->toBeTrue();

        $pdo->exec("DROP TABLE $external.child");
        $schema->dropAllTables(true);
        expect($schema->tables())->toBe([]);
    } finally {
        $pdo->exec('RESET search_path');
        $pdo->exec("DROP SCHEMA IF EXISTS $external CASCADE");
        $pdo->exec("DROP SCHEMA IF EXISTS $local CASCADE");
    }
});

it('rejects a reset writer replaced by a pre-execution observer before any drop', function (): void {
    $connection = migrationEdgeConnection();
    $schema = new SchemaManager($connection);
    $schema->create('reset_pinned', static fn(Blueprint $table) => $table->id());
    $original = $connection->getPdo();
    $listener = static function (QueryExecuting $event) use ($connection): void {
        if ($event->connection === $connection && str_contains($event->sql, 'DROP TABLE')) {
            $connection->reconnect(true);
            $connection->getPdo()->exec('CREATE TABLE reset_pinned (id INTEGER)');
        }
    };
    Events::listen('db.query.executing', $listener);

    try {
        expect(fn() => $schema->dropAllTables(true))
            ->toThrow(ConnectionException::class, 'original real writer');
    } finally {
        Events::forget('db.query.executing', $listener);
    }
    expect($schema->hasTable('reset_pinned'))->toBeTrue();
    $statement = $original->query("SELECT count(*) FROM sqlite_master WHERE name = 'reset_pinned'");
    \PHPUnit\Framework\Assert::assertInstanceOf(PDOStatement::class, $statement);
    expect(dblayerTestInt($statement->fetchColumn()))->toBe(1);
    $statement->closeCursor();
});

it('always releases migration ownership after a failure', function (): void {
    $connection = migrationEdgeConnection();
    $provider = new class implements LockProviderInterface {
        public int $releases = 0;

        #[\Override]
        public function acquire(string $key, float $waitSeconds, float $leaseSeconds = 30.0): LockHandle
        {
            return new LockHandle($key, (string) $waitSeconds, leaseSeconds: $leaseSeconds);
        }

        #[\Override]
        public function refresh(?LockHandle $handle, float $leaseSeconds): bool
        {
            return $handle instanceof LockHandle && $leaseSeconds > 0.0;
        }

        #[\Override]
        public function release(?LockHandle $handle): void
        {
            if ($handle instanceof LockHandle) {
                $this->releases++;
            }
        }
    };
    $migration = migrationEdgeDefinition(
        '20260729000000_failure',
        static fn() => throw new RuntimeException('expected migration failure'),
    );

    expect(fn(): array => (new MigrationRunner($connection, [$migration], $provider))->run())
        ->toThrow(MigrationException::class, 'expected migration failure')
        ->and($provider->releases)->toBe(1);
});

it('rolls back down work when the migration lease is lost after execution', function (): void {
    $connection = migrationEdgeConnection();
    $provider = new class implements LockProviderInterface {
        public int $refreshes = 0;

        #[\Override]
        public function acquire(string $key, float $waitSeconds, float $leaseSeconds = 30.0): LockHandle
        {
            return new LockHandle($key, (string) $waitSeconds, leaseSeconds: $leaseSeconds);
        }

        #[\Override]
        public function refresh(?LockHandle $handle, float $leaseSeconds): bool
        {
            $this->refreshes++;

            return $handle instanceof LockHandle && $leaseSeconds > 0.0 && $this->refreshes < 4;
        }

        #[\Override]
        public function release(?LockHandle $handle): void {}
    };
    $migration = migrationEdgeCreateTable('20260729000000_down_lease', 'down_lease_items');
    $runner = new MigrationRunner($connection, [$migration], $provider);
    expect($runner->run())->toBe(['20260729000000_down_lease']);

    expect(fn(): array => $runner->rollback())
        ->toThrow(MigrationException::class, 'lease')
        ->and((new SchemaManager($connection))->hasTable('down_lease_items'))->toBeTrue()
        ->and($runner->status()[0]['applied'])->toBeTrue();
});

it('preserves the primary migration failure when lock release also fails', function (): void {
    $connection = migrationEdgeConnection();
    $provider = new class implements LockProviderInterface {
        #[\Override]
        public function acquire(string $key, float $waitSeconds, float $leaseSeconds = 30.0): LockHandle
        {
            return new LockHandle($key, (string) $waitSeconds, leaseSeconds: $leaseSeconds);
        }

        #[\Override]
        public function refresh(?LockHandle $handle, float $leaseSeconds): bool
        {
            return $handle instanceof LockHandle && $leaseSeconds > 0.0;
        }

        /**
         * @throws \RuntimeException
         */
        #[\Override]
        public function release(?LockHandle $handle): void
        {
            if ($handle === null) {
                return;
            }

            throw new RuntimeException('release failure');
        }
    };
    $migration = migrationEdgeDefinition(
        '20260729000000_primary_and_release_failure',
        static fn() => throw new RuntimeException('primary migration failure'),
    );

    expect(fn(): array => (new MigrationRunner($connection, [$migration], $provider))->run())
        ->toThrow(MigrationException::class, 'primary migration failure Cleanup also failed: release failure');
});

it('rejects disabled native autocommit before creating a nontransactional ledger', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'migration_autocommit');
    $connection = DB::connection('migration_autocommit');
    $pdo = $connection->getPdo();
    $table = dblayerTable('autocommit_items');
    $ledger = dblayerTable('autocommit_ledger');
    $schema = new SchemaManager($connection);
    $runner = new MigrationRunner($connection, [migrationEdgeCreateTable('autocommit_probe', $table)], table: $ledger);
    $pdo->exec('SET SESSION autocommit = 0');

    try {
        expect(fn(): array => $runner->run())->toThrow(MigrationException::class, 'verified native autocommit');
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pdo->exec('SET SESSION autocommit = 1');
    }
    expect($schema->hasTable($table))->toBeFalse()
        ->and($schema->hasTable($ledger))->toBeFalse();
})->with(static fn(): array => array_values(array_intersect(dblayerAvailableDrivers(), ['mysql', 'mariadb'])));

it('rejects a transactional migration callback that commits its owned transaction early', function (): void {
    $connection = migrationEdgeConnection();
    $schema = new SchemaManager($connection);
    $migration = migrationEdgeDefinition('early_commit', static function (SchemaManager $schema) use ($connection): void {
        $schema->create('early_commit_items', static fn(Blueprint $table) => $table->id());
        $connection->commitTransaction();
    });
    $runner = new MigrationRunner($connection, [$migration]);
    expect(fn(): array => $runner->run())->toThrow(MigrationException::class, 'owned transaction boundary')
        ->and($schema->hasTable('early_commit_items'))->toBeTrue()
        ->and($runner->status()[0]['applied'])->toBeFalse();
});

it('does not finalize a nontransactional ledger marker on an observer-replaced writer', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'migration_observed_writer');
    $connection = DB::connection('migration_observed_writer');
    $schema = new SchemaManager($connection);
    $table = dblayerTable('observed_writer_items');
    $ledger = dblayerTable('observed_writer_ledger');
    $id = 'observed_writer_' . $table;
    $runner = new MigrationRunner($connection, [migrationEdgeCreateTable($id, $table)], table: $ledger);
    $replaced = false;
    $listener = static function (QueryExecuting $event) use ($connection, $ledger, &$replaced): void {
        if (!$replaced && $event->connection === $connection && str_contains(strtolower($event->sql), 'update ') && str_contains($event->sql, $ledger)) {
            $replaced = true;
            $connection->reconnect(true);
        }
    };
    Events::listen('db.query.executing', $listener);
    try {
        expect(fn(): array => $runner->run())->toThrow(MigrationException::class)
            ->and($replaced)->toBeTrue()
            ->and($schema->hasTable($table))->toBeTrue()
            ->and($runner->interrupted()[0])->toMatchArray(['migration' => $id, 'operation' => 'apply', 'intendedBatch' => 1]);
    } finally {
        Events::forget('db.query.executing', $listener);
        $schema->dropIfExists($table);
        $schema->dropIfExists($ledger);
    }
})->with(['mysql', 'mariadb']);

it('rejects replacement of a managed migration transaction at the same depth on the same PDO', function (): void {
    $connection = migrationEdgeConnection();
    $schema = new SchemaManager($connection);
    $migration = migrationEdgeDefinition('replacement_frame', static function (SchemaManager $schema) use ($connection): void {
        $schema->create('replacement_frame_items', static fn(Blueprint $table) => $table->id());
        $connection->commitTransaction();
        $connection->begin();
    });
    $runner = new MigrationRunner($connection, [$migration]);
    try {
        expect(fn(): array => $runner->run())->toThrow(MigrationException::class, 'owned transaction boundary')
            ->and($schema->hasTable('replacement_frame_items'))->toBeTrue()
            ->and($runner->status()[0]['applied'])->toBeFalse();
    } finally {
        if ($connection->managedTransactionLevel() > 0) {
            $connection->rollbackTransaction();
        }
    }
});

it('retains a nontransactional apply marker when a callback replaces the writer', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'migration_writer_apply');
    $connection = DB::connection('migration_writer_apply');
    $schema = new SchemaManager($connection);
    $table = dblayerTable('writer_apply_items');
    $ledger = dblayerTable('writer_apply_ledger');
    $id = 'writer_apply_' . $table;
    $migration = migrationEdgeDefinition($id, static function (SchemaManager $schema) use ($table, $connection): void {
        $schema->create($table, static fn(Blueprint $blueprint) => $blueprint->id());
        $connection->reconnect(true);
    });
    $runner = new MigrationRunner($connection, [$migration], table: $ledger);
    try {
        expect(fn(): array => $runner->run())->toThrow(MigrationException::class, 'original physical writer')
            ->and($schema->hasTable($table))->toBeTrue()
            ->and($runner->interrupted()[0])->toMatchArray(['migration' => $id, 'operation' => 'apply', 'intendedBatch' => 1]);
        $runner->resolveInterruptedApply($id, true, true);
        expect($runner->interrupted())->toBe([])
            ->and($runner->status()[0]['applied'])->toBeTrue();
    } finally {
        $schema->dropIfExists($table);
        $schema->dropIfExists($ledger);
    }
})->with(['mysql', 'mariadb']);

it('retains a nontransactional rollback marker when a callback replaces the writer', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'migration_writer_down');
    $connection = DB::connection('migration_writer_down');
    $schema = new SchemaManager($connection);
    $table = dblayerTable('writer_down_items');
    $ledger = dblayerTable('writer_down_ledger');
    $id = 'writer_down_' . $table;
    $migration = migrationEdgeDefinition(
        $id,
        static fn(SchemaManager $schema) => $schema->create($table, static fn(Blueprint $blueprint) => $blueprint->id()),
        static function (SchemaManager $schema) use ($table, $connection): void {
            $schema->drop($table);
            $connection->reconnect(true);
        },
    );
    $runner = new MigrationRunner($connection, [$migration], table: $ledger);
    try {
        expect($runner->run())->toBe([$id])
            ->and(fn(): array => $runner->rollback())->toThrow(MigrationException::class, 'original physical writer')
            ->and($schema->hasTable($table))->toBeFalse()
            ->and($runner->interrupted()[0])->toMatchArray(['migration' => $id, 'operation' => 'rollback', 'intendedBatch' => 1]);
        $runner->resolveInterruptedRollback($id, true, true);
        expect($runner->interrupted())->toBe([])
            ->and($runner->status()[0]['applied'])->toBeFalse();
    } finally {
        $schema->dropIfExists($table);
        $schema->dropIfExists($ledger);
    }
})->with(['mysql', 'mariadb']);

it('persists interrupted MySQL apply markers until explicitly resolved', function (bool $completed): void {
    $config = dblayerRequireDriver('mysql');
    DB::addConnection($config, 'mysql_partial_ddl');
    $connection = DB::connection('mysql_partial_ddl');
    $table = dblayerTable('mysql_partial_ddl');
    $ledger = dblayerTable('mysql_partial_ledger');
    $schema = new SchemaManager($connection);
    $migration = migrationEdgeDefinition(
        '20260729000000_' . $table,
        static function (SchemaManager $schema) use ($table): void {
            $schema->create($table, static fn(Blueprint $blueprint) => $blueprint->id());
            throw new RuntimeException('mysql ddl failure');
        },
        static fn(SchemaManager $schema) => $schema->dropIfExists($table),
    );
    $runner = new MigrationRunner($connection, [$migration], table: $ledger);

    try {
        expect(fn(): array => $runner->run())
            ->toThrow(MigrationException::class, 'mysql ddl failure')
            ->and($schema->hasTable($table))->toBeTrue()
            ->and($runner->interrupted()[0]['migration'])->toBe($migration->id())
            ->and($runner->interrupted()[0]['batch'])->toBe(-1)
            ->and(fn(): array => $runner->status())->toThrow(MigrationException::class, 'explicit recovery')
            ->and(fn(): array => $runner->run())->toThrow(MigrationException::class, 'explicit recovery')
            ->and(fn(): array => $runner->rollback())->toThrow(MigrationException::class, 'explicit recovery');
        $reopened = new MigrationRunner($connection, [$migration], table: $ledger);
        expect($reopened->interrupted()[0]['batch'])->toBe(-1)
            ->and(fn() => $reopened->resolveInterruptedApply($migration->id(), $completed))
            ->toThrow(MigrationException::class, 'explicit authorization');
        if (!$completed) {
            $schema->drop($table);
        }
        expect(fn() => $reopened->resolveInterruptedApply($migration->id(), $completed, true, static fn(SchemaManager $schema): bool => false))
            ->toThrow(MigrationException::class, 'structural verification failed')
            ->and($reopened->interrupted()[0]['batch'])->toBe(-1);
        $reopened->resolveInterruptedApply(
            $migration->id(),
            $completed,
            true,
            static fn(SchemaManager $schema): bool => $completed
                ? $schema->inspectPrimaryKeyColumns($table) === ['id']
                : !$schema->hasTable($table),
        );
        expect($reopened->interrupted())->toBe([])
            ->and($reopened->status()[0]['applied'])->toBe($completed)
            ->and(fn() => $reopened->resolveInterruptedApply($migration->id(), $completed, true))
            ->toThrow(MigrationException::class, 'No matching');
        $retry = new MigrationRunner($connection, [migrationEdgeCreateTable($migration->id(), $table)], table: $ledger);
        expect($retry->run())->toBe($completed ? [] : [$migration->id()])
            ->and($schema->hasTable($table))->toBeTrue()
            ->and($retry->rollback())->toBe([$migration->id()]);
    } finally {
        $schema->dropIfExists($table);
        $schema->dropIfExists($ledger);
    }
})->with([true, false]);

it('persists interrupted nontransactional rollback and requires direction-specific recovery', function (string $driver, bool $completed): void {
    dblayerAddConnectionForDriver($driver, 'migration_down_marker');
    $connection = DB::connection('migration_down_marker');
    $schema = new SchemaManager($connection);
    $table = dblayerTable('down_items');
    $ledger = dblayerTable('down_ledger');
    $id = 'down_' . $table;
    $migration = migrationEdgeDefinition(
        $id,
        static fn(SchemaManager $schema) => $schema->create($table, static fn(Blueprint $blueprint) => $blueprint->id()),
        static function (SchemaManager $schema) use ($table): void {
            $schema->drop($table);
            throw new RuntimeException('interrupted down');
        },
    );
    $runner = new MigrationRunner($connection, [$migration], table: $ledger);
    try {
        expect($runner->run())->toBe([$id])
            ->and(fn(): array => $runner->rollback())->toThrow(MigrationException::class, 'interrupted down')
            ->and($schema->hasTable($table))->toBeFalse();
        $reopened = new MigrationRunner($connection, [migrationEdgeCreateTable($id, $table)], table: $ledger);
        expect($reopened->interrupted()[0])->toMatchArray(['migration' => $id, 'operation' => 'rollback', 'intendedBatch' => 1])
            ->and(fn(): array => $reopened->run())->toThrow(MigrationException::class, 'explicit recovery')
            ->and(fn() => $reopened->resolveInterruptedApply($id, true, true))->toThrow(MigrationException::class, 'No matching')
            ->and(fn() => $reopened->resolveInterruptedRollback($id, $completed))->toThrow(MigrationException::class, 'explicit authorization');
        if (!$completed) {
            $schema->create($table, static fn(Blueprint $blueprint) => $blueprint->id());
        }
        expect(fn() => $reopened->resolveInterruptedRollback($id, $completed, true, static fn(SchemaManager $schema): bool => false))
            ->toThrow(MigrationException::class, 'structural verification failed')
            ->and($reopened->interrupted()[0]['operation'])->toBe('rollback');
        $reopened->resolveInterruptedRollback(
            $id,
            $completed,
            true,
            static fn(SchemaManager $schema): bool => $completed
                ? !$schema->hasTable($table)
                : $schema->inspectPrimaryKeyColumns($table) === ['id'],
        );
        expect($reopened->interrupted())->toBe([])
            ->and($reopened->status()[0]['applied'])->toBe(!$completed)
            ->and($reopened->run())->toBe($completed ? [$id] : [])
            ->and($reopened->rollback())->toBe([$id]);
    } finally {
        $schema->dropIfExists($table);
        $schema->dropIfExists($ledger);
    }
})->with([
    ['mysql', true], ['mysql', false], ['mariadb', true], ['mariadb', false],
]);

it('skips conditional migrations without applying or previewing them', function (): void {
    $connection = migrationEdgeConnection();
    $migration = new class implements ConditionalMigration {
        #[\Override]
        public function down(SchemaManager $schema, MigrationContext $context): void {}

        #[\Override]
        public function id(): string
        {
            return '20260729000000_disabled_feature';
        }

        #[\Override]
        public function shouldRun(): bool
        {
            return false;
        }

        /**
         * @throws \Infocyph\DBLayer\Exceptions\SchemaException
         * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
         * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
         * @throws \LogicException
         * @throws \Infocyph\DBLayer\Exceptions\SecurityException
         * @throws \Throwable
         */
        #[\Override]
        public function up(SchemaManager $schema, MigrationContext $context): void
        {
            $context->checkpoint();
            $schema->create('disabled_feature', static fn(Blueprint $table) => $table->id());
        }
    };
    $runner = new MigrationRunner($connection, [$migration]);

    expect($runner->pretend())->toBe([])
        ->and($runner->run())->toBe([])
        ->and($runner->status()[0])->toMatchArray(['applied' => false, 'batch' => null])
        ->and((new SchemaManager($connection))->hasTable('disabled_feature'))->toBeFalse();
});

it('supports stepped batches and exact batch rollback', function (): void {
    $connection = migrationEdgeConnection();
    $first = migrationEdgeCreateTable('20260729000000_step_first', 'step_first');
    $second = migrationEdgeCreateTable('20260729000001_step_second', 'step_second');
    $runner = new MigrationRunner($connection, [$first, $second]);
    $schema = new SchemaManager($connection);

    expect($runner->run(true))->toBe([$first->id(), $second->id()])
        ->and(array_column($runner->status(), 'batch'))->toBe([1, 2])
        ->and($runner->rollbackBatch(1))->toBe([$first->id()])
        ->and($schema->hasTable('step_first'))->toBeFalse()
        ->and($schema->hasTable('step_second'))->toBeTrue()
        ->and($runner->rollbackBatch(2))->toBe([$second->id()])
        ->and($schema->hasTable('step_second'))->toBeFalse();
});

it('rejects invalid exact migration batches', function (): void {
    $runner = new MigrationRunner(migrationEdgeConnection(), []);

    expect(fn(): array => $runner->rollbackBatch(0))
        ->toThrow(InvalidArgumentException::class, 'positive');
});

it('refreshes the schema only after explicit authorization', function (): void {
    $connection = migrationEdgeConnection();
    $migration = migrationEdgeCreateTable('20260729000000_refresh', 'refresh_items');
    $runner = new MigrationRunner($connection, [$migration]);
    $schema = new SchemaManager($connection);
    $runner->run();

    expect(fn(): array => $runner->refresh())
        ->toThrow(MigrationException::class, 'explicit authorization')
        ->and($runner->refresh(true))->toBe([$migration->id()])
        ->and($schema->hasTable('refresh_items'))->toBeTrue()
        ->and($runner->status()[0]['applied'])->toBeTrue();
});

it('rejects ledger mutations when a PostgreSQL execution observer changes search path', function (): void {
    $connection = new Connection(
        \Infocyph\DBLayer\Connection\ConnectionConfig::fromArray(dblayerRequireDriver('pgsql')),
        'ledger_observer_namespace',
    );
    $pdo = $connection->getPdo();
    $first = dblayerTable('ledger_observer_first');
    $second = dblayerTable('ledger_observer_second');
    $ledger = dblayerTable('ledger_observer_rows');
    $repository = new MigrationRepository($connection, $ledger);
    $original = new MigrationRepository($connection, $first . '.' . $ledger);
    $replacement = new MigrationRepository($connection, $second . '.' . $ledger);
    $pdo->exec("CREATE SCHEMA $first");
    $pdo->exec("CREATE SCHEMA $second");

    try {
        $original->ensureExists();
        $replacement->ensureExists();
        $pdo->exec("SET search_path TO $first");
        $listener = static function (QueryExecuting $event) use ($connection, $pdo, $ledger, $second): void {
            if ($event->connection === $connection && str_starts_with(strtoupper($event->sql), 'INSERT') && str_contains($event->sql, $ledger)) {
                $pdo->exec("SET search_path TO $second");
            }
        };
        Events::listen('db.query.executing', $listener);
        try {
            expect(fn() => $repository->log('observer_migration', 1))
                ->toThrow(MigrationException::class, 'original session namespace');
        } finally {
            Events::forget('db.query.executing', $listener);
        }

        expect($original->all())->toBe([])
            ->and($replacement->all())->toBe([]);
        $pdo->exec("SET search_path TO $first");
        $repository->log('observer_migration', 1);
        expect($original->applied())->toBe(['observer_migration' => 1])
            ->and($replacement->all())->toBe([]);
    } finally {
        $pdo->exec('RESET search_path');
        $pdo->exec("DROP SCHEMA IF EXISTS $second CASCADE");
        $pdo->exec("DROP SCHEMA IF EXISTS $first CASCADE");
    }
});

it('fences PostgreSQL ledger reads and creation against executing observer namespace changes', function (): void {
    $connection = new Connection(
        \Infocyph\DBLayer\Connection\ConnectionConfig::fromArray(dblayerRequireDriver('pgsql')),
        'ledger_read_create_namespace',
    );
    $pdo = $connection->getPdo();
    $first = dblayerTable('ledger_read_first');
    $second = dblayerTable('ledger_read_second');
    $ledger = dblayerTable('ledger_read_rows');
    $repository = new MigrationRepository($connection, $ledger);
    $original = new MigrationRepository($connection, $first . '.' . $ledger);
    $replacement = new MigrationRepository($connection, $second . '.' . $ledger);
    $pdo->exec("CREATE SCHEMA $first");
    $pdo->exec("CREATE SCHEMA $second");

    try {
        $original->ensureExists();
        $replacement->ensureExists();
        $original->log('original', 1);
        $replacement->log('replacement', 2);
        $pdo->exec("SET search_path TO $first");
        $readListener = static function (QueryExecuting $event) use ($connection, $pdo, $second): void {
            if ($event->connection === $connection && str_contains(strtolower($event->sql), 'maximum_batch')) {
                $pdo->exec("SET search_path TO $second");
            }
        };
        Events::listen('db.query.executing', $readListener);
        try {
            expect(fn(): int => $repository->nextBatch())->toThrow(MigrationException::class, 'original session namespace');
        } finally {
            Events::forget('db.query.executing', $readListener);
        }
        $pdo->exec("SET search_path TO $first");
        expect($repository->nextBatch())->toBe(2);

        $newLedger = dblayerTable('ledger_create_rows');
        $createListener = static function (QueryExecuting $event) use ($connection, $pdo, $second, $newLedger): void {
            if ($event->connection === $connection && str_starts_with(strtoupper($event->sql), 'CREATE TABLE') && str_contains($event->sql, $newLedger)) {
                $pdo->exec("SET search_path TO $second");
            }
        };
        Events::listen('db.query.executing', $createListener);
        try {
            expect(fn() => new MigrationRepository($connection, $newLedger)->ensureExists())
                ->toThrow(MigrationException::class, 'original session namespace');
        } finally {
            Events::forget('db.query.executing', $createListener);
        }
        expect(new MigrationRepository($connection, $first . '.' . $newLedger)->exists())->toBeFalse()
            ->and(new MigrationRepository($connection, $second . '.' . $newLedger)->exists())->toBeFalse();
    } finally {
        $pdo->exec('RESET search_path');
        $pdo->exec("DROP SCHEMA IF EXISTS $second CASCADE");
        $pdo->exec("DROP SCHEMA IF EXISTS $first CASCADE");
    }
});

it('rejects SQLite temporary migration ledger shadows before reading or mutating', function (): void {
    $connection = migrationEdgeConnection();
    $pdo = $connection->getPdo();
    $repository = new MigrationRepository($connection, 'ledger_shadow');
    $permanent = new MigrationRepository($connection, 'main.ledger_shadow');
    $permanent->ensureExists();
    $permanent->log('original', 1);
    $pdo->exec('CREATE TEMP TABLE ledger_shadow (migration TEXT PRIMARY KEY, batch INTEGER, applied_at TEXT)');
    try {
        expect(fn(): array => $repository->all())->toThrow(MigrationException::class, 'shadowed')
            ->and(fn() => $repository->log('unexpected', 2))->toThrow(MigrationException::class, 'shadowed')
            ->and(fn() => $repository->ensureExists())->toThrow(MigrationException::class, 'shadowed')
            ->and($permanent->applied())->toBe(['original' => 1]);
    } finally {
        $pdo->exec('DROP TABLE temp.ledger_shadow');
    }
    expect($repository->applied())->toBe(['original' => 1]);

    $listener = static function (QueryExecuting $event) use ($connection, $pdo): void {
        if ($event->connection === $connection && str_starts_with(strtoupper($event->sql), 'INSERT') && str_contains($event->sql, 'ledger_shadow')) {
            $pdo->exec('CREATE TEMP TABLE ledger_shadow (migration TEXT PRIMARY KEY, batch INTEGER, applied_at TEXT)');
        }
    };
    Events::listen('db.query.executing', $listener);
    try {
        expect(fn() => $repository->log('observer', 2))->toThrow(MigrationException::class, 'shadowed');
    } finally {
        Events::forget('db.query.executing', $listener);
    }
    expect($permanent->applied())->toBe(['original' => 1]);
    $pdo->exec('DROP TABLE temp.ledger_shadow');
});

it('requires explicit qualification for SQLite attached database migration ledgers', function (): void {
    $connection = migrationEdgeConnection();
    $pdo = $connection->getPdo();
    $pdo->exec("ATTACH DATABASE ':memory:' AS auxiliary");
    $attached = new MigrationRepository($connection, 'auxiliary.attached_ledger');
    $attached->ensureExists();
    $attached->log('attached', 1);

    $unqualified = new MigrationRepository($connection, 'attached_ledger');
    expect(fn(): array => $unqualified->all())->toThrow(MigrationException::class, 'shadowed')
        ->and(fn() => $unqualified->ensureExists())->toThrow(MigrationException::class, 'shadowed')
        ->and($attached->applied())->toBe(['attached' => 1]);
});

it('rejects PostgreSQL temporary ledger targets and same-namespace relation replacement', function (): void {
    $connection = new Connection(
        \Infocyph\DBLayer\Connection\ConnectionConfig::fromArray(dblayerRequireDriver('pgsql')),
        'ledger_relation_identity',
    );
    $pdo = $connection->getPdo();
    $schema = dblayerTable('ledger_identity_schema');
    $name = dblayerTable('ledger_identity_rows');
    $old = dblayerTable('ledger_identity_old');
    $repository = new MigrationRepository($connection, $name);
    $permanent = new MigrationRepository($connection, $schema . '.' . $name);
    $pdo->exec("CREATE SCHEMA $schema");

    try {
        $pdo->exec("SET search_path TO $schema");
        $permanent->ensureExists();
        $permanent->log('original', 1);
        $pdo->exec("CREATE TEMP TABLE $name (migration TEXT PRIMARY KEY, batch INTEGER, applied_at TEXT)");
        try {
            expect(fn(): array => $repository->all())->toThrow(MigrationException::class, 'permanent logged table')
                ->and(fn() => $repository->log('shadow', 2))->toThrow(MigrationException::class, 'permanent logged table')
                ->and($permanent->applied())->toBe(['original' => 1]);
        } finally {
            $pdo->exec("DROP TABLE pg_temp.$name");
        }

        $listener = static function (QueryExecuting $event) use ($connection, $pdo, $schema, $name, $old): void {
            if ($event->connection === $connection && str_starts_with(strtoupper($event->sql), 'INSERT') && str_contains($event->sql, $name)) {
                $pdo->exec("ALTER TABLE $schema.$name RENAME TO $old");
                $pdo->exec("CREATE TABLE $schema.$name (migration TEXT PRIMARY KEY, batch INTEGER, applied_at TIMESTAMP)");
            }
        };
        Events::listen('db.query.executing', $listener);
        try {
            expect(fn() => $repository->log('replacement', 2))->toThrow(MigrationException::class, 'original relation identity');
        } finally {
            Events::forget('db.query.executing', $listener);
        }

        expect($permanent->all())->toBe([])
            ->and(new MigrationRepository($connection, $schema . '.' . $old)->applied())->toBe(['original' => 1]);
    } finally {
        $pdo->exec('RESET search_path');
        $pdo->exec("DROP SCHEMA IF EXISTS $schema CASCADE");
    }
});

it('rejects MySQL-family temporary migration ledgers including qualified shadows', function (string $driver): void {
    $connection = new Connection(
        \Infocyph\DBLayer\Connection\ConnectionConfig::fromArray(dblayerRequireDriver($driver)),
        'mysql_family_ledger_shadow',
    );
    $pdo = $connection->getPdo();
    $name = dblayerTable('family_ledger_shadow');
    $absent = dblayerTable('family_ledger_absent');
    $repository = new MigrationRepository($connection, $name);
    $qualified = new MigrationRepository($connection, $connection->getDatabaseName() . '.' . $name);
    $schema = new SchemaManager($connection);

    try {
        $repository->ensureExists();
        $repository->log('original', 1);
        $pdo->exec("CREATE TEMPORARY TABLE $name (migration VARCHAR(255) PRIMARY KEY, batch INTEGER, applied_at TIMESTAMP)");
        try {
            expect(fn(): array => $repository->all())->toThrow(MigrationException::class, 'permanent ordinary table')
                ->and(fn() => $qualified->log('shadow', 2))->toThrow(MigrationException::class, 'permanent ordinary table')
                ->and(fn() => $repository->ensureExists())->toThrow(MigrationException::class, 'permanent ordinary table');
        } finally {
            $pdo->exec("DROP TEMPORARY TABLE $name");
        }
        expect($repository->applied())->toBe(['original' => 1]);

        $listener = static function (QueryExecuting $event) use ($connection, $pdo, $name): void {
            if ($event->connection === $connection && str_starts_with(strtoupper($event->sql), 'INSERT') && str_contains($event->sql, $name)) {
                $pdo->exec("CREATE TEMPORARY TABLE $name (migration VARCHAR(255) PRIMARY KEY, batch INTEGER, applied_at TIMESTAMP)");
            }
        };
        Events::listen('db.query.executing', $listener);
        try {
            expect(fn() => $repository->log('observer', 2))->toThrow(MigrationException::class, 'permanent ordinary table');
        } finally {
            Events::forget('db.query.executing', $listener);
            $pdo->exec("DROP TEMPORARY TABLE IF EXISTS $name");
        }
        expect($qualified->applied())->toBe(['original' => 1]);

        $pdo->exec("CREATE TEMPORARY TABLE $absent (migration VARCHAR(255) PRIMARY KEY, batch INTEGER, applied_at TIMESTAMP)");
        try {
            expect(fn() => new MigrationRepository($connection, $absent)->ensureExists())->toThrow(MigrationException::class, 'permanent ordinary table');
        } finally {
            $pdo->exec("DROP TEMPORARY TABLE $absent");
        }
        expect($schema->hasTable($absent))->toBeFalse();
    } finally {
        $schema->dropIfExists($name);
        $schema->dropIfExists($absent);
    }
})->with(['mysql', 'mariadb']);

it('rejects SQL Server views and same-namespace migration ledger replacement', function (): void {
    $connection = new Connection(
        \Infocyph\DBLayer\Connection\ConnectionConfig::fromArray(dblayerRequireDriver('mssql')),
        'mssql_ledger_relation',
    );
    $pdo = $connection->getPdo();
    $name = dblayerTable('mssql_ledger_identity');
    $old = dblayerTable('mssql_ledger_old');
    $view = dblayerTable('mssql_ledger_view');
    $repository = new MigrationRepository($connection, 'dbo.' . $name);
    $schema = new SchemaManager($connection);

    try {
        $repository->ensureExists();
        $repository->log('original', 1);
        $pdo->exec("CREATE VIEW dbo.$view AS SELECT migration, batch, applied_at FROM dbo.$name");
        try {
            $viewRepository = new MigrationRepository($connection, 'dbo.' . $view);
            expect(fn(): array => $viewRepository->all())->toThrow(MigrationException::class, 'permanent ordinary table')
                ->and(fn() => $viewRepository->ensureExists())->toThrow(MigrationException::class, 'permanent ordinary table');
        } finally {
            $pdo->exec("DROP VIEW dbo.$view");
        }
        $listener = static function (QueryExecuting $event) use ($connection, $pdo, $name, $old): void {
            if ($event->connection === $connection && str_starts_with(strtoupper($event->sql), 'INSERT') && str_contains($event->sql, $name)) {
                $pdo->exec("EXEC sp_rename N'dbo.$name', N'$old'");
                $pdo->exec("CREATE TABLE dbo.$name (migration NVARCHAR(255) PRIMARY KEY, batch INTEGER, applied_at DATETIME2)");
            }
        };
        Events::listen('db.query.executing', $listener);
        try {
            expect(fn() => $repository->log('replacement', 2))->toThrow(MigrationException::class, 'original relation identity');
        } finally {
            Events::forget('db.query.executing', $listener);
        }

        expect($repository->all())->toBe([])
            ->and(new MigrationRepository($connection, 'dbo.' . $old)->applied())->toBe(['original' => 1]);
    } finally {
        $schema->dropIfExists('dbo.' . $name);
        $schema->dropIfExists('dbo.' . $old);
    }
});

it('retains original PostgreSQL ledger relation identity across a complete runner operation', function (): void {
    $connection = new Connection(
        \Infocyph\DBLayer\Connection\ConnectionConfig::fromArray(dblayerRequireDriver('pgsql')),
        'runner_ledger_identity',
    );
    $pdo = $connection->getPdo();
    $schema = dblayerTable('runner_ledger_schema');
    $ledger = dblayerTable('runner_ledger_rows');
    $old = dblayerTable('runner_ledger_old');
    $qualified = $schema . '.' . $ledger;
    $repository = new MigrationRepository($connection, $qualified);
    $replace = new ArrayIterator([true, false]);
    $pdo->exec("CREATE SCHEMA $schema");

    try {
        $repository->ensureExists();
        $repository->log('original', 1);
        $migration = migrationEdgeDefinition('replacement_probe', static function () use ($pdo, $schema, $ledger, $old, $replace): void {
            $enabled = $replace->current();
            $replace->next();
            if ($enabled === true) {
                $pdo->exec("ALTER TABLE $schema.$ledger RENAME TO $old");
                $pdo->exec("CREATE TABLE $schema.$ledger (migration TEXT PRIMARY KEY, batch INTEGER, applied_at TIMESTAMP)");
            }
        });
        $runner = new MigrationRunner($connection, [$migration], table: $qualified);
        expect(fn(): array => $runner->run())->toThrow(MigrationException::class, 'original relation identity')
            ->and($repository->applied())->toBe(['original' => 1])
            ->and(new SchemaManager($connection)->hasTable($schema . '.' . $old))->toBeFalse()
            ->and($pdo->inTransaction())->toBeFalse();

        expect($runner->run())->toBe(['replacement_probe'])
            ->and($repository->applied())->toBe(['original' => 1, 'replacement_probe' => 2]);
    } finally {
        $pdo->exec("DROP SCHEMA IF EXISTS $schema CASCADE");
    }
});

it('rejects changed SQLite database attachment mappings during ledger execution', function (): void {
    $connection = migrationEdgeConnection();
    $pdo = $connection->getPdo();
    $repository = new MigrationRepository($connection, 'attachment_guard_ledger');
    $repository->ensureExists();
    $repository->log('original', 1);
    $listener = static function (QueryExecuting $event) use ($connection, $pdo): void {
        if ($event->connection === $connection && str_starts_with(strtoupper($event->sql), 'INSERT') && str_contains($event->sql, 'attachment_guard_ledger')) {
            $pdo->exec("ATTACH DATABASE ':memory:' AS unexpected");
        }
    };
    Events::listen('db.query.executing', $listener);
    try {
        expect(fn() => $repository->log('unexpected', 2))->toThrow(MigrationException::class, 'original session namespace');
    } finally {
        Events::forget('db.query.executing', $listener);
        $pdo->exec('DETACH DATABASE unexpected');
    }
    expect($repository->applied())->toBe(['original' => 1]);
    $repository->log('normal', 2);
    expect($repository->applied())->toBe(['original' => 1, 'normal' => 2]);
});

it('rejects an SQLite attached ledger redirected to a different database file', function (): void {
    $connection = migrationEdgeConnection();
    $pdo = $connection->getPdo();
    $first = tempnam(sys_get_temp_dir(), 'dblayer-ledger-');
    $second = tempnam(sys_get_temp_dir(), 'dblayer-ledger-');
    \PHPUnit\Framework\Assert::assertIsString($first);
    \PHPUnit\Framework\Assert::assertIsString($second);
    $attach = $pdo->prepare('ATTACH DATABASE ? AS auxiliary');
    \PHPUnit\Framework\Assert::assertInstanceOf(PDOStatement::class, $attach);
    $repository = new MigrationRepository($connection, 'auxiliary.ledger_file');
    try {
        $attach->execute([$first]);
        $attach->closeCursor();
        $repository->ensureExists();
        $repository->log('original', 1);
        $pdo->exec('DETACH DATABASE auxiliary');
        $attach->execute([$second]);
        $attach->closeCursor();
        $repository->ensureExists();
        $pdo->exec('DETACH DATABASE auxiliary');
        $attach->execute([$first]);
        $attach->closeCursor();

        $listener = static function (QueryExecuting $event) use ($connection, $pdo, $attach, $second): void {
            if ($event->connection === $connection && str_starts_with(strtoupper($event->sql), 'INSERT') && str_contains($event->sql, 'ledger_file')) {
                $pdo->exec('DETACH DATABASE auxiliary');
                $attach->execute([$second]);
                $attach->closeCursor();
            }
        };
        Events::listen('db.query.executing', $listener);
        try {
            expect(fn() => $repository->log('redirected', 2))->toThrow(MigrationException::class, 'original session namespace');
        } finally {
            Events::forget('db.query.executing', $listener);
        }
        expect($repository->all())->toBe([]);
        $pdo->exec('DETACH DATABASE auxiliary');
        $attach->execute([$first]);
        $attach->closeCursor();
        expect($repository->applied())->toBe(['original' => 1]);
    } finally {
        $pdo->exec('DETACH DATABASE auxiliary');
        unlink($first);
        unlink($second);
    }
});

it('rejects migration ledger batch overflow before applying another migration', function (): void {
    $connection = migrationEdgeConnection();
    $repository = new MigrationRepository($connection);
    $repository->ensureExists();
    $connection->table('migrations')->insert([
        'migration' => 'existing',
        'batch' => PHP_INT_MAX - 1,
        'applied_at' => '2026-01-01 00:00:00',
    ]);
    expect($repository->nextBatch())->toBe(PHP_INT_MAX);
    $connection->table('migrations')->where('migration', 'existing')->update(['batch' => PHP_INT_MAX]);
    expect(fn(): int => $repository->nextBatch())->toThrow(MigrationException::class, 'batch number is exhausted');

    $migration = migrationEdgeCreateTable('new_migration', 'overflow_items');
    $runner = new MigrationRunner($connection, [$migration]);
    expect(fn() => $runner->run())->toThrow(MigrationException::class)
        ->and(new SchemaManager($connection)->hasTable('overflow_items'))->toBeFalse();
});
