<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Exceptions\QueryException;

it('classifies real native constraint failures without guessing their target', function (string $driver): void {
    $options = $driver === 'sqlite' ? ['options' => [Pdo\Sqlite::ATTR_EXTENDED_RESULT_CODES => true]] : [];
    dblayerAddConnectionForDriver($driver, 'native_error_kind', $options);
    $connection = DB::connection('native_error_kind');
    $parent = dblayerTable('error_kind_parent');
    $child = dblayerTable('error_kind_child');

    try {
        $connection->statement("create table {$parent} (id integer not null primary key)");
        $connection->statement("create table {$child} (id integer not null primary key, parent_id integer not null, qty integer not null check (qty >= 0), foreign key (parent_id) references {$parent}(id))");
        $connection->table($parent)->insert(['id' => 1]);
        $connection->table($child)->insert(['id' => 1, 'parent_id' => 1, 'qty' => 0]);

        $ambiguous = $driver === 'mssql' ? 'foreign_key_or_check' : null;
        foreach ([
            ['unique', 1, 1, 0],
            [$ambiguous ?? 'foreign_key', 2, 2, 0],
            [$ambiguous ?? 'check', 2, 1, -1],
            ['not_null', 2, 1, null],
        ] as [$expected, $id, $parentId, $quantity]) {
            try {
                $connection->table($child)->insert(['id' => $id, 'parent_id' => $parentId, 'qty' => $quantity]);
                \PHPUnit\Framework\Assert::fail('The native statement should have rejected the row.');
            } catch (QueryException $failure) {
                expect($failure->nativeConstraintKind($driver))->toBe($expected)
                    ->and($failure->isNativeUniqueViolation($driver))->toBe($expected === 'unique');
            }
        }
    } finally {
        $connection->statement("drop table if exists {$child}");
        $connection->statement("drop table if exists {$parent}");
    }
})->with('dblayer_drivers');

it('preserves bound float precision and signed bigint values on the native session', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'native_numeric_types');
    $connection = DB::connection('native_numeric_types');
    $floatType = match ($driver) {
        'pgsql' => 'double precision',
        'mssql' => 'float(53)',
        'sqlite' => 'real',
        default => 'double',
    };
    $integerType = match ($driver) {
        'mysql', 'mariadb' => 'signed',
        'sqlite' => 'integer',
        default => 'bigint',
    };
    $precision = ini_get('precision');
    ini_set('precision', '8');
    try {
        $value = 1.2345678901234567;
        $read = $connection->scalar("select cast(? as {$floatType})", [$value]);
        expect($read)->toBe($value);

        $read = $connection->scalar("select cast(? as {$integerType})", ['9223372036854775807']);
        expect(is_int($read) || is_string($read) ? (string) $read : null)->toBe('9223372036854775807');

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $read = $connection->scalar('select cast(cast(? as char) as unsigned)', ['18446744073709551615']);
            expect($read)->toBe('18446744073709551615');
        }
        if ($driver !== 'sqlite') {
            $decimal = '12345678901234567890.123456789012345678';
            $read = $connection->scalar('select cast(? as decimal(38, 18))', [$decimal]);
            expect($read)->toBe($decimal);
        }
    } finally {
        ini_set('precision', $precision);
    }
})->with('dblayer_drivers');

it('reports PostgreSQL statement timeout as cancellation or timeout from the native SQLSTATE', function (): void {
    dblayerAddConnectionForDriver('pgsql', 'native_timeout_kind');
    $connection = DB::connection('native_timeout_kind');
    $connection->statement('set statement_timeout = 25');

    try {
        $connection->scalar('select pg_catalog.pg_sleep(1)');
        \PHPUnit\Framework\Assert::fail('PostgreSQL should have interrupted the statement.');
    } catch (ConnectionException $failure) {
        expect($failure->nativeSqlState())->toBe('57014')
            ->and($failure->nativeFailureKind('pgsql'))->toBe('cancelled_or_timeout');
    } finally {
        $connection->statement('reset statement_timeout');
    }
});

it('runs core query and transaction flow on available drivers', function (string $driver): void {
    $config = dblayerRequireDriver($driver);

    DB::addConnection($config, 'matrix');
    DB::setDefaultConnection('matrix');

    $table = 'matrix_items_' . $driver;

    DB::statement("drop table if exists {$table}");
    DB::statement(
        "create table {$table} (
            id integer primary key,
            name varchar(100) not null,
            qty integer not null
        )",
    );

    expect(DB::table($table)->insert([
        'id' => 1,
        'name' => 'alpha',
        'qty' => 1,
    ]))->toBeTrue();

    expect(DB::table($table)->count())->toBe(1);

    DB::transaction(static function (Connection $connection) use ($table): void {
        $connection->table($table)
            ->where('id', '=', 1)
            ->update(['qty' => 2]);
    });

    expect(dblayerTestInt(DB::table($table)->where('id', '=', 1)->value('qty')))->toBe(2);

    try {
        DB::transaction(static function (Connection $connection) use ($table): void {
            $connection->table($table)->insert([
                'id' => 2,
                'name' => 'rolled-back',
                'qty' => 99,
            ]);

            throw new RuntimeException('rollback me');
        });
    } catch (Throwable) {
        // expected rollback path
    }

    expect(DB::table($table)->count())->toBe(1);

    DB::statement("drop table if exists {$table}");
    DB::purge();
})->with('dblayer_drivers');

it('applies effective vendor-specific connection configuration', function (string $driver): void {
    $config = dblayerRequireDriver($driver);

    if (in_array($driver, ['mysql', 'mariadb'], true)) {
        $config['charset'] = 'utf8mb4';
        $config['collation'] = 'utf8mb4_unicode_ci';
    } elseif ($driver === 'pgsql') {
        $config['charset'] = 'UTF8';
        $config['schema'] = 'public';
        $config['timeout'] = 5;
    }

    DB::addConnection($config, 'effective_config');
    $connection = DB::connection('effective_config');

    if (in_array($driver, ['mysql', 'mariadb'], true)) {
        expect($connection->scalar('select @@character_set_connection'))->toBe('utf8mb4')
            ->and($connection->scalar('select @@collation_connection'))->toBe('utf8mb4_unicode_ci');
    } elseif ($driver === 'pgsql') {
        expect($connection->scalar("select current_setting('client_encoding')"))->toBe('UTF8')
            ->and($connection->scalar("select current_setting('search_path')"))->toBe('public');
    } elseif ($driver === 'mssql') {
        expect(dblayerTestInt($connection->scalar('select 1')))->toBe(1)
            ->and($connection->getConfig()->toArray())->toMatchArray([
                'encrypt' => (bool) ($config['encrypt'] ?? true),
                'trust_server_certificate' => (bool) ($config['trust_server_certificate'] ?? false),
                'application_intent' => 'ReadWrite',
            ])
            ->and($connection->getConfig()->toArray())->not->toHaveKey('schema');
    } else {
        expect($connection->scalar('select 1'))->toBe(1)
            ->and($connection->getConfig()->toArray())->not->toHaveKeys([
                'host',
                'charset',
                'collation',
                'schema',
            ]);
    }
})->with('dblayer_drivers');

it('preserves each pdo drivers native boolean result type', function (string $driver): void {
    DB::addConnection(dblayerRequireDriver($driver), 'native_boolean');
    $connection = DB::connection('native_boolean');

    $truthy = $driver === 'mssql'
        ? $connection->scalar('select cast(1 as bit)')
        : $connection->scalar('select true');
    $falsey = $driver === 'mssql'
        ? $connection->scalar('select cast(0 as bit)')
        : $connection->scalar('select false');

    if ($driver === 'pgsql') {
        expect($truthy)->toBeTrue()
            ->and($falsey)->toBeFalse();
    } else {
        expect($truthy)->toBe(1)
            ->and($falsey)->toBe(0);
    }
})->with('dblayer_drivers');


it('isolates shared PostgreSQL result caches by effective schema', function (): void {
    $baseConfig = dblayerRequireDriver('pgsql');
    $suffix = bin2hex(random_bytes(4));
    $schemaA = 'cache_scope_a_' . $suffix;
    $schemaB = 'cache_scope_b_' . $suffix;
    $admin = new Connection(ConnectionConfig::fromArray($baseConfig), 'cache-scope-admin');
    $first = null;
    $second = null;

    try {
        $admin->statement("create schema {$schemaA}");
        $admin->statement("create schema {$schemaB}");
        $admin->statement("create table {$schemaA}.items (id integer primary key, value text not null)");
        $admin->statement("create table {$schemaB}.items (id integer primary key, value text not null)");
        $admin->insert("insert into {$schemaA}.items (id, value) values (?, ?)", [1, 'schema-a']);
        $admin->insert("insert into {$schemaB}.items (id, value) values (?, ?)", [1, 'schema-b']);

        $cache = Cache::memory('dblayer-pg-schema-' . $suffix);
        $first = new Connection(
            ConnectionConfig::fromArray(array_replace($baseConfig, ['schema' => $schemaA])),
            'shared',
        );
        $second = new Connection(
            ConnectionConfig::fromArray(array_replace($baseConfig, ['schema' => $schemaB])),
            'shared',
        );
        $first->setQueryCache($cache);
        $second->setQueryCache($cache);

        $firstRows = $first->table('items')->cacheFor(60)->get();
        $secondRows = $second->table('items')->cacheFor(60)->get();

        expect($firstRows[0]['value'] ?? null)->toBe('schema-a')
            ->and($secondRows[0]['value'] ?? null)->toBe('schema-b')
            ->and($first->cacheScopeFingerprint())->not->toBe($second->cacheScopeFingerprint());
    } finally {
        $first?->disconnect();
        $second?->disconnect();
        $admin->statement("drop schema if exists {$schemaA} cascade");
        $admin->statement("drop schema if exists {$schemaB} cascade");
        $admin->disconnect();
    }
});


it('restores PostgreSQL statement_timeout before connection reuse', function (): void {
    $connection = new Connection(
        ConnectionConfig::fromArray(dblayerRequireDriver('pgsql')),
        'pgsql-timeout-reset',
    );

    $connection->setQueryTimeoutMs(123);

    expect($connection->scalar("select current_setting('statement_timeout')"))->toBe('123ms')
        ->and($connection->resetRuntimeStateForReuse())->toBeTrue()
        ->and($connection->getQueryTimeoutMs())->toBeNull()
        ->and($connection->scalar("select current_setting('statement_timeout')"))->toBe('0');

    $connection->disconnect();
});

it('preserves qualified PostgreSQL scope and native transactions with server-managed startup schema', function (): void {
    $base = dblayerRequireDriver('pgsql');
    $port = dblayerEnvFirst(['DBLAYER_TEST_PROXY_PORT']);
    $config = array_replace($base, ['schema_startup' => false]);
    if ($port !== null) {
        $config['port'] = (int) $port;
    }

    $direct = new Connection(ConnectionConfig::fromArray($base), 'direct-reference');
    $proxy = new Connection(ConnectionConfig::fromArray($config), 'server-managed');
    $suffix = bin2hex(random_bytes(4));
    $schema = 'proxy_scope_' . $suffix;
    $table = $schema . '.ledger';
    $effects = 0;
    try {
        $direct->statement("create schema {$schema}");
        $direct->statement("create table {$table} (id integer primary key, score integer not null)");
        expect($proxy->getPdo()->getAttribute(PDO::ATTR_EMULATE_PREPARES))->toBeFalse();
        $backend = dblayerTestInt($proxy->scalar('select pg_backend_pid()'));

        for ($id = 1; $id <= 10; ++$id) {
            $proxy->transaction(static function (Connection $active) use ($table, $id, $backend, &$effects): void {
                $owner = dblayerTestInt($active->scalar('select pg_backend_pid()'));
                $active->table($table)->insert(['id' => $id, 'score' => $id]);
                $active->beginTransaction();
                $active->table($table)->where('id', '=', $id)->update(['score' => -1]);
                $active->rollbackTransaction();

                expect(dblayerTestInt($active->table($table)->where('id', '=', $id)->value('score')))->toBe($id)
                    ->and(dblayerTestInt($active->scalar('select pg_backend_pid()')))->toBe($owner);
                if (getenv('DBLAYER_TEST_PROXY_MODE') === 'session') {
                    expect($owner)->toBe($backend);
                }
                $active->afterCommit(static function () use (&$effects): void {
                    ++$effects;
                });
            });
            expect(dblayerTestInt($proxy->table($table)->where('id', '=', $id)->value('score')))->toBe($id);
        }
        expect($effects)->toBe(10)
            ->and($proxy->transactionLevel())->toBe(0)
            ->and($direct->table($table)->orderBy('id')->pluck('score'))->toBe(range(1, 10));
    } finally {
        $proxy->disconnect();
        $direct->statement("drop schema if exists {$schema} cascade");
        $direct->disconnect();
    }
});


it('claims a unique key atomically without changing existing rows on native conflict-target drivers', function (string $driver): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver($driver)), 'atomic-claims');
    $table = 'dblayer_atomic_claims';
    $connection->statement('drop table if exists dblayer_atomic_claims');
    $connection->statement('create table dblayer_atomic_claims (id integer primary key, external_id integer not null unique, value integer not null check (value > 0))');

    try {
        $connection->transaction(static function (Connection $database) use ($table): void {
            expect($database->table($table)->insertIfAbsent(['id' => 1, 'external_id' => 10, 'value' => 1], ['id']))->toBeTrue()
                ->and($database->table($table)->insertIfAbsent(['id' => 1, 'external_id' => 11, 'value' => 2], ['id']))->toBeFalse()
                ->and($database->table($table)->insertIfAbsent(['id' => 2, 'external_id' => 12, 'value' => 3], ['id']))->toBeTrue()
                ->and(dblayerTestInt($database->table($table)->where('id', '=', 1)->value('value')))->toBe(1);
        });

        expect($connection->table($table)->count())->toBe(2)
            ->and($connection->transactionLevel())->toBe(0)
            ->and(fn() => $connection->table($table)->insertIfAbsent(['id' => 3, 'external_id' => 10, 'value' => 1], ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn() => $connection->table($table)->insertIfAbsent(['id' => 3, 'external_id' => 13, 'value' => 0], ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn() => $connection->table($table)->insertIfAbsent(['id' => 3, 'external_id' => 13, 'value' => 1], ['value']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn() => $connection->table($table)->insertIfAbsent([], ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn() => $connection->table($table)->insertIfAbsent(['id' => 3], ['missing']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and($connection->table($table)->count())->toBe(2);
    } finally {
        $connection->statement('drop table if exists dblayer_atomic_claims');
        $connection->disconnect();
    }
})->with(['pgsql', 'sqlite']);

it('preserves nested savepoint ownership and composite atomic claim outcomes', function (string $driver): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver($driver)), 'atomic-nested-claims');
    $table = 'dblayer_atomic_nested_claims';
    $connection->statement('drop table if exists dblayer_atomic_nested_claims');
    $connection->statement('create table dblayer_atomic_nested_claims (tenant_id integer not null, claim_id integer not null, value integer not null, primary key (tenant_id, claim_id))');

    try {
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $connection->statement("set session sql_mode = 'STRICT_TRANS_TABLES'");
        }

        $connection->transaction(static function (Connection $database) use ($table): void {
            $target = ['tenant_id', 'claim_id'];
            expect($database->table($table)->insertIfAbsent(['tenant_id' => 1, 'claim_id' => 1, 'value' => 10], $target))->toBeTrue();
            $database->beginTransaction();
            expect($database->table($table)->insertIfAbsent(['tenant_id' => 1, 'claim_id' => 1, 'value' => 20], $target))->toBeFalse()
                ->and($database->table($table)->insertIfAbsent(['tenant_id' => 1, 'claim_id' => 2, 'value' => 30], $target))->toBeTrue()
                ->and($database->transactionLevel())->toBe(2);
            $database->rollbackTransaction();
            expect($database->transactionLevel())->toBe(1)
                ->and($database->table($table)->count())->toBe(1)
                ->and($database->table($table)->insertIfAbsent(['tenant_id' => 1, 'claim_id' => 2, 'value' => 40], $target))->toBeTrue()
                ->and($database->table($table)->insertIfAbsent(['tenant_id' => 2, 'claim_id' => 1, 'value' => 50], $target))->toBeTrue();
        });

        expect($connection->transactionLevel())->toBe(0)
            ->and($connection->table($table)->orderBy('tenant_id')->orderBy('claim_id')->pluck('value'))->toBe([10, 40, 50]);

        $connection->beginTransaction();
        expect($connection->table($table)->insertIfAbsent(['tenant_id' => 2, 'claim_id' => 2, 'value' => 60], ['tenant_id', 'claim_id']))->toBeTrue();
        $connection->rollbackTransaction();
        expect($connection->table($table)->count())->toBe(3)
            ->and($connection->transactionLevel())->toBe(0);
    } finally {
        while ($connection->transactionLevel() > 0) {
            $connection->rollbackTransaction();
        }
        $connection->statement('drop table if exists dblayer_atomic_nested_claims');
        $connection->disconnect();
    }
})->with('dblayer_drivers');

it('proves MySQL-family duplicate metadata does not identify the requested key', function (string $driver): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver($driver)), 'atomic-duplicate-metadata');
    $pdo = $connection->getPdo();
    $pdo->exec('drop table if exists dblayer_claim_metadata');
    $pdo->exec('create table dblayer_claim_metadata (id integer primary key, external_id integer not null unique, value integer not null) engine=InnoDB');
    $pdo->exec('insert into dblayer_claim_metadata (id, external_id, value) values (1, 10, 1)');

    try {
        foreach (['insert into dblayer_claim_metadata values (1, 11, 2)', 'insert into dblayer_claim_metadata values (2, 10, 2)'] as $sql) {
            try {
                $pdo->exec($sql);
                throw new LogicException('Expected native duplicate-key failure.');
            } catch (PDOException $failure) {
                expect($failure->errorInfo[0] ?? null)->toBe('23000')
                    ->and(dblayerTestInt($failure->errorInfo[1] ?? null))->toBe(1062);
                if ($driver === 'mysql') {
                    $pdo->exec('GET DIAGNOSTICS CONDITION 1 @dblayer_claim_constraint = CONSTRAINT_NAME, @dblayer_claim_table = TABLE_NAME');
                    $diagnostics = $pdo->query('select @dblayer_claim_constraint, @dblayer_claim_table');
                    \PHPUnit\Framework\Assert::assertInstanceOf(PDOStatement::class, $diagnostics);
                    expect($diagnostics->fetchAll(PDO::FETCH_NUM))->toBe([['', '']]);
                    $diagnostics->closeCursor();
                }
            }
        }
        expect($connection->table('dblayer_claim_metadata')->count())->toBe(1);
    } finally {
        $pdo->exec('drop table if exists dblayer_claim_metadata');
        $connection->disconnect();
    }
})->with(['mysql', 'mariadb']);

it('characterizes SQL Server conditional insert outcomes before enabling the claim capability', function (): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver('mssql')), 'atomic-sqlserver-probe');
    $pdo = $connection->getPdo();
    $pdo->exec('drop table if exists dbo.dblayer_claim_probe');
    $pdo->exec('create table dbo.dblayer_claim_probe (id integer primary key, external_id integer not null unique, value integer not null check (value > 0))');

    try {
        $compiled = $connection->getCompiler()->compile(
            $connection->table('dbo.dblayer_claim_probe')->toInsertPayload(
                [['id' => 1, 'external_id' => 10, 'value' => 1]],
                mode: 'claim',
                uniqueBy: ['id'],
            ),
        );
        $statement = $pdo->prepare($compiled->sql);
        \PHPUnit\Framework\Assert::assertInstanceOf(PDOStatement::class, $statement);
        $pdo->beginTransaction();
        $statement->execute($compiled->bindings);
        expect(array_map(dblayerTestInt(...), $statement->fetchAll(PDO::FETCH_COLUMN)))->toBe([1]);
        $statement->closeCursor();
        $statement->execute([1, 11, 2]);
        expect($statement->fetchAll(PDO::FETCH_COLUMN))->toBe([]);
        $statement->closeCursor();
        $statement->execute([2, 12, 3]);
        expect(array_map(dblayerTestInt(...), $statement->fetchAll(PDO::FETCH_COLUMN)))->toBe([2]);
        $statement->closeCursor();
        $pdo->commit();
        expect(fn(): bool => $statement->execute([3, 10, 4]))->toThrow(PDOException::class);
        $statement->closeCursor();
        expect($connection->table('dbo.dblayer_claim_probe')->count())->toBe(2);
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pdo->exec('drop table if exists dbo.dblayer_claim_probe');
        $connection->disconnect();
    }
});

it('preserves configured SQLite busy timeout across query budgets and runtime reuse', function (): void {
    $connection = new Connection(ConnectionConfig::fromArray([
        'driver' => 'sqlite',
        'database' => ':memory:',
        'options' => [PDO::ATTR_TIMEOUT => 3],
    ]), 'sqlite-timeout-reset');
    $pdo = $connection->getPdo();
    $timeout = static function () use ($pdo): int {
        $statement = $pdo->query('pragma busy_timeout');
        \PHPUnit\Framework\Assert::assertInstanceOf(PDOStatement::class, $statement);
        $value = dblayerTestInt($statement->fetchColumn());
        $statement->closeCursor();

        return $value;
    };
    expect($timeout())->toBe(3000);
    $connection->setQueryTimeoutMs(123);
    expect($timeout())->toBe(123);
    $connection->setQueryTimeoutMs(null);
    expect($timeout())->toBe(3000);
    $connection->setQueryTimeoutMs(50);
    expect($connection->resetRuntimeStateForReuse())->toBeTrue()
        ->and($timeout())->toBe(3000);
    $connection->disconnect();
});

it('reports operation-aware native returning support without changing declared capability', function (string $driver): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver($driver)), 'native-returning-capability');
    $declared = $connection->supportsReturning();
    $native = $driver !== 'mysql';
    expect($connection->supportsNativeReturning())->toBe($native)
        ->and($connection->supportsNativeReturning(upsert: true))->toBe($native)
        ->and($connection->supportsNativeReturning(\Infocyph\DBLayer\Query\Core\QueryType::UPDATE))->toBeFalse()
        ->and($connection->supportsNativeReturning(\Infocyph\DBLayer\Query\Core\QueryType::DELETE))->toBeFalse()
        ->and($connection->supportsReturning())->toBe($declared);
    $connection->disconnect();
    expect($connection->supportsNativeReturning())->toBe($native);
    $connection->disconnect();
})->with('dblayer_drivers');

it('rejects PostgreSQL user trigger suppression before atomic claim execution', function (): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver('pgsql')), 'atomic-trigger-guard');
    $connection->statement('create table dblayer_trigger_claim (id integer primary key)');
    $connection->statement('create function dblayer_suppress_claim() returns trigger language plpgsql as $$ begin return null; end; $$');
    $connection->statement('create trigger suppress_claim before insert on dblayer_trigger_claim for each row execute function dblayer_suppress_claim()');
    try {
        expect(fn(): bool => $connection->table('dblayer_trigger_claim')->insertIfAbsent(['id' => 1], ['id']))
            ->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class, 'eligible ordinary table');
        expect($connection->table('dblayer_trigger_claim')->count())->toBe(0);
        $connection->statement('drop trigger suppress_claim on dblayer_trigger_claim');
        expect($connection->table('dblayer_trigger_claim')->insertIfAbsent(['id' => 1], ['id']))->toBeTrue();
    } finally {
        $connection->statement('drop table if exists dblayer_trigger_claim');
        $connection->statement('drop function if exists dblayer_suppress_claim()');
        $connection->disconnect();
    }
});

it('claims the sole MySQL-family unique key with strict native INSERT independent of FOUND_ROWS', function (string $driver, bool $foundRows): void {
    $config = dblayerRequireDriver($driver);
    $config['options'] = [\Pdo\Mysql::ATTR_FOUND_ROWS => $foundRows];
    $connection = new Connection(ConnectionConfig::fromArray($config), 'strict-atomic-claim');
    $pdo = $connection->getPdo();
    $pdo->exec("set session sql_mode = 'STRICT_TRANS_TABLES'");
    $pdo->exec('create table dblayer_strict_claim (tenant_id integer not null, id integer not null, value varchar(10) not null check (value <> \'bad\'), primary key (tenant_id, id)) engine=InnoDB');
    $target = ['tenant_id', 'id'];
    try {
        $connection->transaction(static function (Connection $active) use ($target): void {
            $query = $active->table('dblayer_strict_claim');
            expect($query->insertIfAbsent(['tenant_id' => 1, 'id' => 1, 'value' => 'one'], $target))->toBeTrue()
                ->and($query->insertIfAbsent(['tenant_id' => 1, 'id' => 1, 'value' => 'changed'], $target))->toBeFalse()
                ->and($query->insertIfAbsent(['tenant_id' => 1, 'id' => 2, 'value' => 'two'], $target))->toBeTrue()
                ->and($active->transactionLevel())->toBe(1);
        });
        $query = $connection->table('dblayer_strict_claim');
        expect(fn(): bool => $query->insertIfAbsent(['tenant_id' => 1, 'id' => 3, 'value' => null], $target))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        expect(fn(): bool => $query->insertIfAbsent(['tenant_id' => 1, 'id' => 3, 'value' => 'too-long-for-column'], $target))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        expect($query->orderBy('id')->pluck('value'))->toBe(['one', 'two']);
        $pdo->exec('alter table dblayer_strict_claim add unique (value)');
        expect(fn(): bool => $query->insertIfAbsent(['tenant_id' => 1, 'id' => 3, 'value' => 'one'], $target))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        $pdo->exec('alter table dblayer_strict_claim drop index value');
        $pdo->exec("set session sql_mode = ''");
        expect(fn(): bool => $query->insertIfAbsent(['tenant_id' => 1, 'id' => 3, 'value' => 'three'], $target))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        expect($query->count())->toBe(2);
    } finally {
        $pdo->exec('drop table if exists dblayer_strict_claim');
        $connection->disconnect();
    }
})->with([['mysql', false], ['mysql', true], ['mariadb', false], ['mariadb', true]]);

it('executes qualified SQL Server conditional claims with exact integer keys and XACT_ABORT', function (): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver('mssql')), 'atomic-sqlserver-runtime');
    $pdo = $connection->getPdo();
    $pdo->exec('set xact_abort on');
    $pdo->exec('create table dbo.dblayer_claim_runtime (tenant_id int not null, id bigint not null, external_id int not null unique, value int not null constraint dblayer_claim_value_positive check (value > 0), primary key (tenant_id, id))');
    $target = ['tenant_id', 'id'];
    try {
        $connection->transaction(static function (Connection $active) use ($target): void {
            $query = $active->table('dbo.dblayer_claim_runtime');
            expect($query->insertIfAbsent(['tenant_id' => 1, 'id' => 1, 'external_id' => 10, 'value' => 1], $target))->toBeTrue()
                ->and($query->insertIfAbsent(['tenant_id' => 1, 'id' => 1, 'external_id' => 11, 'value' => 2], $target))->toBeFalse()
                ->and($query->insertIfAbsent(['tenant_id' => 1, 'id' => 2, 'external_id' => 12, 'value' => 3], $target))->toBeTrue()
                ->and($active->transactionLevel())->toBe(1);
        });
        $query = $connection->table('dbo.dblayer_claim_runtime');
        expect(fn(): bool => $query->insertIfAbsent(['tenant_id' => 1, 'id' => 3, 'external_id' => 10, 'value' => 4], $target))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        expect(fn(): bool => $query->insertIfAbsent(['tenant_id' => 1, 'id' => '3', 'external_id' => 13, 'value' => 4], $target))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        expect(fn(): bool => $query->insertIfAbsent(['tenant_id' => 1, 'id' => 3, 'external_id' => 13, 'value' => 4], ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        expect($query->orderBy('id')->pluck('value'))->toBe([1, 3]);
        $pdo->exec('set ansi_warnings off');
        try {
            expect(fn(): bool => $query->insertIfAbsent(['tenant_id' => 1, 'id' => 3, 'external_id' => 13, 'value' => 4], $target))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
            expect($query->count())->toBe(2);
        } finally {
            $pdo->exec('set ansi_warnings on');
        }
        $pdo->exec('alter table dbo.dblayer_claim_runtime nocheck constraint dblayer_claim_value_positive');
        expect(fn(): bool => $query->insertIfAbsent(['tenant_id' => 1, 'id' => 3, 'external_id' => 13, 'value' => 0], $target))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        $pdo->exec('alter table dbo.dblayer_claim_runtime check constraint dblayer_claim_value_positive');
        expect(fn(): bool => $query->insertIfAbsent(['tenant_id' => 1, 'id' => 3, 'external_id' => 13, 'value' => 4], $target))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn(): bool => $query->insertIfAbsentAny(['tenant_id' => 1, 'id' => 3, 'external_id' => 13, 'value' => 4]))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and($query->count())->toBe(2);
        $pdo->exec('alter table dbo.dblayer_claim_runtime with check check constraint dblayer_claim_value_positive');
        expect(fn(): bool => $query->insertIfAbsent(['tenant_id' => 1, 'id' => 3, 'external_id' => 13, 'value' => 0], $target))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        $pdo->exec('create unique index dblayer_ignore_dup on dbo.dblayer_claim_runtime (value) with (ignore_dup_key = on)');
        expect(fn(): bool => $query->insertIfAbsent(['tenant_id' => 1, 'id' => 3, 'external_id' => 13, 'value' => 1], $target))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        expect($query->count())->toBe(2);
    } finally {
        $pdo->exec('drop table if exists dbo.dblayer_claim_runtime');
        $connection->disconnect();
    }
});

it('rejects PostgreSQL claim sessions that disable native foreign key checks', function (): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver('pgsql')), 'atomic-pg-integrity');
    $pdo = $connection->getPdo();
    $pdo->exec('create table dblayer_claim_parent (id integer primary key)');
    $pdo->exec('create table dblayer_claim_child (id integer primary key, parent_id integer not null references dblayer_claim_parent(id))');
    try {
        $pdo->exec('insert into dblayer_claim_parent values (1)');
        $query = $connection->table('dblayer_claim_child');
        $pdo->exec('set session_replication_role = replica');
        expect(fn(): bool => $query->insertIfAbsent(['id' => 1, 'parent_id' => 2], ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        $pdo->exec('set session_replication_role = origin');
        $pdo->exec('alter table dblayer_claim_child disable trigger all');
        expect(fn(): bool => $query->insertIfAbsent(['id' => 1, 'parent_id' => 2], ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        $pdo->exec('alter table dblayer_claim_child enable trigger all');
        expect(fn(): bool => $query->insertIfAbsent(['id' => 1, 'parent_id' => 2], ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        expect($query->count())->toBe(0)
            ->and($query->insertIfAbsent(['id' => 1, 'parent_id' => 1], ['id']))->toBeTrue()
            ->and($query->insertIfAbsent(['id' => 1, 'parent_id' => 1], ['id']))->toBeFalse();
    } finally {
        $pdo->exec('set session_replication_role = origin');
        $pdo->exec('drop table if exists dblayer_claim_child');
        $pdo->exec('drop table if exists dblayer_claim_parent');
        $connection->disconnect();
    }
});

it('attributes MySQL-family multi-key claims to the requested business index', function (string $driver): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver($driver)), 'atomic-multi-key');
    $pdo = $connection->getPdo();
    $pdo->exec("set session sql_mode = 'STRICT_TRANS_TABLES'");
    $pdo->exec("set session lc_messages = 'en_US'");
    $pdo->exec('create table dblayer_multi_claim (id integer auto_increment primary key, token varchar(128) not null, family varchar(128) not null, constraint uq_token unique (token), constraint uq_family unique (family)) engine=InnoDB');
    try {
        $native = $connection->getDriver();
        \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\DBLayer\Driver\MySQLFamily\AbstractMySqlFamilyDriver::class, $native);
        expect($native->isStrictClaimTableEligible($pdo, 'dblayer_multi_claim', ['token']))->toBeTrue()
            ->and($native->isStrictClaimTableEligible($pdo, 'dblayer_multi_claim', []))->toBeFalse()
            ->and($native->isStrictClaimTableEligible($pdo, 'dblayer_multi_claim', ['missing']))->toBeFalse();
        $connection->transaction(static function (Connection $active): void {
            $query = $active->table('dblayer_multi_claim');
            expect($query->insertIfAbsent(['token' => 'token-a', 'family' => 'family-a'], ['token']))->toBeTrue()
                ->and($query->insertIfAbsent(['token' => 'token-a', 'family' => 'family-b'], ['token']))->toBeFalse()
                ->and(fn() => $query->insertIfAbsent(['token' => 'token-b', 'family' => 'family-a'], ['token']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
                ->and($query->insertIfAbsent(['token' => 'token-c', 'family' => 'family-c'], ['token']))->toBeTrue()
                ->and($active->transactionLevel())->toBe(1);
        });
        expect($connection->table('dblayer_multi_claim')->count())->toBe(2);
    } finally {
        $pdo->exec('drop table if exists dblayer_multi_claim');
        $connection->disconnect();
    }
})->with(['mysql', 'mariadb']);

it('claims SQL Server text and UUID keys using native stored key conversion', function (): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver('mssql')), 'atomic-text-uuid');
    $pdo = $connection->getPdo();
    $pdo->exec('set xact_abort on');
    $pdo->exec('create table dbo.dblayer_text_claim (id int identity primary key, token varchar(16) collate Latin1_General_100_CI_AS not null unique, family uniqueidentifier not null unique, value int not null)');
    try {
        $native = $connection->getDriver();
        \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\DBLayer\Driver\SQLServer\SQLServerDriver::class, $native);
        expect($native->isConditionalClaimTableEligible($pdo, 'dbo.dblayer_text_claim', ['token' => 'Token-A']))->toBeTrue()
            ->and($native->isConditionalClaimTableEligible($pdo, 'dbo.dblayer_text_claim', ['token' => str_repeat('a', 17)]))->toBeFalse();
        $connection->transaction(static function (Connection $active): void {
            $query = $active->table('dbo.dblayer_text_claim');
            expect($query->insertIfAbsent(['token' => 'Token-A', 'family' => '12345678-1234-1234-1234-123456789abc', 'value' => 1], ['token']))->toBeTrue()
                ->and($query->insertIfAbsent(['token' => 'token-a', 'family' => '22345678-1234-1234-1234-123456789abc', 'value' => 2], ['token']))->toBeFalse()
                ->and($query->insertIfAbsent(['token' => 'token-b', 'family' => '12345678-1234-1234-1234-123456789ABC', 'value' => 3], ['family']))->toBeFalse()
                ->and($query->insertIfAbsent(['token' => 'token-c', 'family' => '32345678-1234-1234-1234-123456789abc', 'value' => 4], ['family']))->toBeTrue()
                ->and($active->transactionLevel())->toBe(1);
        });
        $query = $connection->table('dbo.dblayer_text_claim');
        expect(fn() => $query->insertIfAbsent(['token' => str_repeat('a', 17), 'family' => '42345678-1234-1234-1234-123456789abc', 'value' => 5], ['token']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn() => $query->insertIfAbsent(['token' => 'token-d', 'family' => '12345678-1234-1234-1234-123456789abc-extra', 'value' => 5], ['family']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn() => $query->insertIfAbsent(['token' => 'token-d', 'family' => '12345678-1234-1234-1234-123456789abc', 'value' => 5], ['token']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and($query->count())->toBe(2);
    } finally {
        $pdo->exec('drop table if exists dbo.dblayer_text_claim');
        $connection->disconnect();
    }
});

it('supports explicitly targetless native claims without relaxing targeted error semantics', function (string $driver): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver($driver)), 'any-unique-claim');
    $table = 'dblayer_any_claim';
    if (in_array($driver, ['mysql', 'mariadb'], true)) {
        $connection->statement("set session sql_mode = 'STRICT_TRANS_TABLES'");
    }
    $connection->statement('create table dblayer_any_claim (id integer primary key, external_id integer not null unique, value integer not null check (value > 0))');
    try {
        $connection->transaction(static function (Connection $active) use ($table): void {
            $query = $active->table($table);
            expect($query->insertIfAbsentAny(['id' => 1, 'external_id' => 10, 'value' => 1]))->toBeTrue()
                ->and($query->insertIfAbsentAny(['id' => 1, 'external_id' => 11, 'value' => 2]))->toBeFalse()
                ->and($query->insertIfAbsentAny(['id' => 2, 'external_id' => 10, 'value' => 3]))->toBeFalse()
                ->and($query->insertIfAbsentAny(['id' => 2, 'external_id' => 12, 'value' => 4]))->toBeTrue()
                ->and($active->transactionLevel())->toBe(1);
        });
        $query = $connection->table($table);
        expect(fn() => $query->insertIfAbsentAny(['id' => 3, 'external_id' => 13, 'value' => 0]))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn() => $query->insertIfAbsent(['id' => 3, 'external_id' => 13, 'value' => 1], []))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and($query->count())->toBe(2);
    } finally {
        $connection->statement('drop table if exists dblayer_any_claim');
        $connection->disconnect();
    }
})->with(['pgsql', 'sqlite', 'mysql', 'mariadb']);

it('supports SQL Server targetless strict claims without altering caller XACT_ABORT or ownership', function (): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver('mssql')), 'any-unique-sqlserver');
    $pdo = $connection->getPdo();
    $pdo->exec('set implicit_transactions off');
    $pdo->exec('set xact_abort on');
    $pdo->exec('create table dbo.dblayer_any_sqlserver (id int identity primary key, token varchar(64) not null unique, family varchar(64) not null unique, value int not null check (value > 0))');
    try {
        $query = $connection->table('dbo.dblayer_any_sqlserver');
        $native = $connection->getDriver();
        \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\DBLayer\Driver\SQLServer\SQLServerDriver::class, $native);
        $state = $pdo->query("SELECT @@TRANCOUNT, XACT_STATE(), @@OPTIONS, SESSIONPROPERTY('ANSI_WARNINGS'), HAS_PERMS_BY_NAME(DB_NAME(), 'DATABASE', 'VIEW DEFINITION')");
        \PHPUnit\Framework\Assert::assertInstanceOf(PDOStatement::class, $state);
        $snapshot = $state->fetch(PDO::FETCH_NUM);
        $state->closeCursor();
        \PHPUnit\Framework\Assert::assertSame(0, $native->anyClaimTransactionCount($pdo, 'dbo.dblayer_any_sqlserver'), 'Autocommit preflight state: ' . json_encode($snapshot, JSON_THROW_ON_ERROR));
        expect($query->insertIfAbsentAny(['token' => 'token-a', 'family' => 'family-a', 'value' => 1]))->toBeTrue()
            ->and($query->insertIfAbsentAny(['token' => 'token-a', 'family' => 'family-b', 'value' => 2]))->toBeFalse()
            ->and($query->insertIfAbsentAny(['token' => 'token-b', 'family' => 'family-a', 'value' => 3]))->toBeFalse();
        $connection->transaction(static function (Connection $active): void {
            expect(fn() => $active->table('dbo.dblayer_any_sqlserver')->insertIfAbsentAny(['token' => 'token-c', 'family' => 'family-c', 'value' => 4]))
                ->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
                ->and($active->transactionLevel())->toBe(1)
                ->and($active->table('dbo.dblayer_any_sqlserver')->insertIfAbsent(['token' => 'token-c', 'family' => 'family-c', 'value' => 4], ['token']))->toBeTrue();
        });
        expect($query->count())->toBe(2);
        $pdo->exec('set xact_abort off');
        $pdo->exec('set implicit_transactions on');
        try {
            expect(fn() => $query->insertIfAbsentAny(['token' => 'unmanaged', 'family' => 'unmanaged', 'value' => 1]))
                ->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
            $state = $pdo->query('SELECT @@TRANCOUNT');
            \PHPUnit\Framework\Assert::assertInstanceOf(PDOStatement::class, $state);
            expect(dblayerTestInt($state->fetchColumn()))->toBe(0);
            $state->closeCursor();
        } finally {
            $pdo->exec('set implicit_transactions off');
        }
        $connection->transaction(static function (Connection $active) use ($native): void {
            $pdo = $active->getPdo();
            $state = $pdo->query('SELECT @@TRANCOUNT, XACT_STATE(), @@OPTIONS');
            \PHPUnit\Framework\Assert::assertInstanceOf(PDOStatement::class, $state);
            $snapshot = $state->fetch(PDO::FETCH_NUM);
            $state->closeCursor();
            \PHPUnit\Framework\Assert::assertNotNull($native->anyClaimTransactionCount($pdo, 'dbo.dblayer_any_sqlserver'), 'Owned transaction preflight state: ' . json_encode($snapshot, JSON_THROW_ON_ERROR));
            $query = $active->table('dbo.dblayer_any_sqlserver');
            expect($query->insertIfAbsentAny(['token' => 'token-a', 'family' => 'family-d', 'value' => 5]))->toBeFalse()
                ->and($query->insertIfAbsentAny(['token' => 'token-d', 'family' => 'family-d', 'value' => 6]))->toBeTrue()
                ->and($active->transactionLevel())->toBe(1);
        });
        expect(fn() => $query->insertIfAbsentAny(['token' => 'token-e', 'family' => 'family-e', 'value' => 0]))
            ->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and($query->count())->toBe(3);
    } finally {
        $pdo->exec('drop table if exists dbo.dblayer_any_sqlserver');
        $connection->disconnect();
    }
});

it('rejects PostgreSQL targetless claims on exclusion-index tables without changing targeted claims', function (): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver('pgsql')), 'claim-exclusion');
    $table = 'dblayer_claim_exclusion';
    $connection->statement('create table dblayer_claim_exclusion (id integer primary key, slot int4range not null, exclude using gist (slot with &&))');
    try {
        $query = $connection->table($table);
        expect($query->insertIfAbsent(['id' => 1, 'slot' => '[1,5)'], ['id']))->toBeTrue()
            ->and(fn() => $query->insertIfAbsentAny(['id' => 2, 'slot' => '[2,4)']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn() => $query->insertIfAbsentAny(['id' => 3, 'slot' => '[8,10)']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn() => $query->insertIfAbsent(['id' => 2, 'slot' => '[2,4)'], ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and($query->count())->toBe(1);
    } finally {
        $connection->statement('drop table dblayer_claim_exclusion');
        $connection->disconnect();
    }
});

it('rejects SQL Server targetless claims when dependent indexed views can raise unrelated duplicate errors', function (): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver('mssql')), 'claim-indexed-view');
    $pdo = $connection->getPdo();
    $pdo->exec('SET ANSI_NULLS ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET QUOTED_IDENTIFIER ON; SET NUMERIC_ROUNDABORT OFF; SET XACT_ABORT OFF; SET IMPLICIT_TRANSACTIONS OFF');
    $pdo->exec('create table dbo.dblayer_claim_view_base (id int not null primary key, category int not null)');
    try {
        $pdo->exec('create view dbo.dblayer_claim_view with schemabinding as select category from dbo.dblayer_claim_view_base');
        $pdo->exec('create unique clustered index uq_dblayer_claim_view on dbo.dblayer_claim_view(category)');
        $query = $connection->table('dbo.dblayer_claim_view_base');
        expect($query->insertIfAbsent(['id' => 1, 'category' => 1], ['id']))->toBeTrue();
        try {
            $pdo->exec('insert into dbo.dblayer_claim_view_base (id, category) values (2, 1)');
            throw new RuntimeException('Indexed-view duplicate did not fail.');
        } catch (PDOException $failure) {
            expect($failure->errorInfo[0] ?? null)->toBe('23000')
                ->and(in_array($failure->errorInfo[1] ?? null, [2601, 2627, '2601', '2627'], true))->toBeTrue();
        }
        expect(fn() => $query->insertIfAbsent(['id' => 2, 'category' => 1], ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn() => $query->insertIfAbsentAny(['id' => 2, 'category' => 1]))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn() => $query->insertIfAbsentAny(['id' => 3, 'category' => 3]))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and($query->count())->toBe(1);
    } finally {
        $pdo->exec('drop view if exists dbo.dblayer_claim_view');
        $pdo->exec('drop table if exists dbo.dblayer_claim_view_base');
        $connection->disconnect();
    }
});

it('requires a visible native unique key for targetless claims on every engine', function (string $driver): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver($driver)), 'claim-require-unique');
    $pdo = $connection->getPdo();
    if (in_array($driver, ['mysql', 'mariadb'], true)) {
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
    } elseif ($driver === 'mssql') {
        $pdo->exec('SET XACT_ABORT OFF; SET IMPLICIT_TRANSACTIONS OFF');
    }
    $table = 'dblayer_claim_no_unique';
    $connection->statement('create table dblayer_claim_no_unique (id integer not null, value integer not null)');
    try {
        $query = $connection->table($table);
        expect(fn() => $query->insertIfAbsentAny(['id' => 1, 'value' => 1]))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and($query->count())->toBe(0);
        $connection->statement('create unique index uq_dblayer_claim_no_unique on dblayer_claim_no_unique (id)');
        expect($query->insertIfAbsentAny(['id' => 1, 'value' => 1]))->toBeTrue()
            ->and($query->insertIfAbsentAny(['id' => 1, 'value' => 2]))->toBeFalse()
            ->and($query->count())->toBe(1);
    } finally {
        $connection->statement('drop table dblayer_claim_no_unique');
        $connection->disconnect();
    }
})->with('dblayer_drivers');

it('attributes composite MySQL-family claims without hiding competing unique-key failures', function (string $driver): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver($driver)), 'claim-composite-business-key');
    $pdo = $connection->getPdo();
    $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
    $pdo->exec("SET SESSION lc_messages = 'en_US'");
    $pdo->exec('create table dblayer_claim_business_key (id int primary key, tenant int not null, token varchar(32) not null, family varchar(32) not null unique, constraint uq_claim_business_key unique (tenant, token)) engine=InnoDB');
    try {
        $query = $connection->table('dblayer_claim_business_key');
        $target = ['token', 'tenant'];
        expect($query->insertIfAbsent(['id' => 1, 'tenant' => 1, 'token' => 'a', 'family' => 'first'], $target))->toBeTrue()
            ->and($query->insertIfAbsent(['id' => 2, 'tenant' => 1, 'token' => 'a', 'family' => 'second'], $target))->toBeFalse()
            ->and($query->insertIfAbsent(['id' => 2, 'tenant' => 2, 'token' => 'a', 'family' => 'second'], $target))->toBeTrue()
            ->and(fn() => $query->insertIfAbsent(['id' => 1, 'tenant' => 3, 'token' => 'a', 'family' => 'third'], $target))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn() => $query->insertIfAbsent(['id' => 3, 'tenant' => 3, 'token' => 'a', 'family' => 'first'], $target))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and($query->count())->toBe(2);
    } finally {
        $pdo->exec('drop table if exists dblayer_claim_business_key');
        $connection->disconnect();
    }
})->with(['mysql', 'mariadb']);

it('uses SQL Server declared collations and stored representations in composite claims', function (): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver('mssql')), 'claim-composite-collation');
    $pdo = $connection->getPdo();
    $pdo->exec('SET XACT_ABORT ON; SET ANSI_WARNINGS ON');
    $pdo->exec('create table dbo.dblayer_claim_collation (id int primary key, tenant int not null, token nvarchar(8) collate Latin1_General_100_CS_AS not null, region nchar(4) collate Latin1_General_100_CI_AS not null, family uniqueidentifier not null, unique (tenant, token, region), unique (family))');
    try {
        $query = $connection->table('dbo.dblayer_claim_collation');
        $target = ['region', 'token', 'tenant'];
        $first = ['id' => 1, 'tenant' => 1, 'token' => 'Token', 'region' => 'US', 'family' => '00000000-0000-0000-0000-000000000001'];
        $second = ['id' => 2, 'tenant' => 1, 'token' => 'Token', 'region' => 'us  ', 'family' => '00000000-0000-0000-0000-000000000002'];
        expect($query->insertIfAbsent($first, $target))->toBeTrue()
            ->and($query->insertIfAbsent($second, $target))->toBeFalse()
            ->and($query->insertIfAbsent(array_replace($second, ['token' => 'token']), $target))->toBeTrue()
            ->and(fn() => $query->insertIfAbsent(array_replace($second, ['id' => 3, 'token' => 'other']), $target))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn() => $query->insertIfAbsent(array_replace($first, ['token' => '123456789']), $target))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn() => $query->insertIfAbsent(array_replace($first, ['token' => 'é']), $target))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and($query->count())->toBe(2);
    } finally {
        $pdo->exec('drop table if exists dbo.dblayer_claim_collation');
        $connection->disconnect();
    }
});

it('preserves targetless claim outcomes across savepoints and outer rollback', function (string $driver): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver($driver)), 'claim-any-savepoint');
    $pdo = $connection->getPdo();
    if (in_array($driver, ['mysql', 'mariadb'], true)) {
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
    } elseif ($driver === 'mssql') {
        $pdo->exec('SET XACT_ABORT OFF; SET IMPLICIT_TRANSACTIONS OFF');
    }
    $table = 'dblayer_claim_any_savepoint';
    $connection->statement('create table dblayer_claim_any_savepoint (id int primary key, token varchar(32) not null unique)');
    try {
        $connection->beginTransaction();
        $query = $connection->table($table);
        expect($query->insertIfAbsentAny(['id' => 1, 'token' => 'outer']))->toBeTrue();
        $connection->beginTransaction();
        expect($query->insertIfAbsentAny(['id' => 2, 'token' => 'outer']))->toBeFalse()
            ->and($query->insertIfAbsentAny(['id' => 2, 'token' => 'inner']))->toBeTrue();
        $connection->rollbackTransaction();
        expect($connection->transactionLevel())->toBe(1)
            ->and($query->count())->toBe(1)
            ->and($query->insertIfAbsentAny(['id' => 2, 'token' => 'inner']))->toBeTrue();
        $connection->rollbackTransaction();
        expect($connection->transactionLevel())->toBe(0)
            ->and($query->count())->toBe(0)
            ->and($query->insertIfAbsentAny(['id' => 1, 'token' => 'outer']))->toBeTrue();
    } finally {
        while ($connection->transactionLevel() > 0) {
            $connection->rollbackTransaction();
        }
        $connection->statement('drop table dblayer_claim_any_savepoint');
        $connection->disconnect();
    }
})->with('dblayer_drivers');

it('requires trusted SQL Server foreign keys for both atomic claim modes', function (): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver('mssql')), 'atomic-sqlserver-trust');
    $pdo = $connection->getPdo();
    $pdo->exec('CREATE TABLE dbo.dblayer_claim_trust_parent (id INT PRIMARY KEY)');
    $pdo->exec('CREATE TABLE dbo.dblayer_claim_trust_child (id INT PRIMARY KEY, parent_id INT NOT NULL CONSTRAINT dblayer_claim_trust_fk REFERENCES dbo.dblayer_claim_trust_parent(id))');

    try {
        $pdo->exec('INSERT INTO dbo.dblayer_claim_trust_parent VALUES (1)');
        $query = $connection->table('dbo.dblayer_claim_trust_child');
        $pdo->exec('ALTER TABLE dbo.dblayer_claim_trust_child NOCHECK CONSTRAINT dblayer_claim_trust_fk');
        $pdo->exec('ALTER TABLE dbo.dblayer_claim_trust_child CHECK CONSTRAINT dblayer_claim_trust_fk');
        expect(fn(): bool => $query->insertIfAbsent(['id' => 1, 'parent_id' => 1], ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn(): bool => $query->insertIfAbsentAny(['id' => 1, 'parent_id' => 1]))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and($query->count())->toBe(0);

        $pdo->exec('ALTER TABLE dbo.dblayer_claim_trust_child WITH CHECK CHECK CONSTRAINT dblayer_claim_trust_fk');
        expect($query->insertIfAbsent(['id' => 1, 'parent_id' => 1], ['id']))->toBeTrue()
            ->and($query->insertIfAbsentAny(['id' => 1, 'parent_id' => 1]))->toBeFalse();
    } finally {
        $pdo->exec('DROP TABLE IF EXISTS dbo.dblayer_claim_trust_child');
        $pdo->exec('DROP TABLE IF EXISTS dbo.dblayer_claim_trust_parent');
        $connection->disconnect();
    }
});

it('requires PostgreSQL validated constraints and rejects row-security claim targets', function (): void {
    $connection = new Connection(ConnectionConfig::fromArray(dblayerRequireDriver('pgsql')), 'atomic-pg-trust');
    $pdo = $connection->getPdo();
    $pdo->exec('CREATE TABLE dblayer_claim_trust_parent (id INTEGER PRIMARY KEY)');
    $pdo->exec('CREATE TABLE dblayer_claim_trust_child (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL)');

    try {
        $pdo->exec('INSERT INTO dblayer_claim_trust_parent VALUES (1)');
        $query = $connection->table('dblayer_claim_trust_child');
        $values = ['id' => 1, 'parent_id' => 1];
        $pdo->exec('ALTER TABLE dblayer_claim_trust_child ADD CONSTRAINT dblayer_claim_trust_fk FOREIGN KEY (parent_id) REFERENCES dblayer_claim_trust_parent(id) NOT VALID');
        expect(fn(): bool => $query->insertIfAbsent($values, ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn(): bool => $query->insertIfAbsentAny($values))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        $pdo->exec('ALTER TABLE dblayer_claim_trust_child VALIDATE CONSTRAINT dblayer_claim_trust_fk');
        $pdo->exec('ALTER TABLE dblayer_claim_trust_child ADD CONSTRAINT dblayer_claim_trust_ck CHECK (id > 0) NOT VALID');
        expect(fn(): bool => $query->insertIfAbsent($values, ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn(): bool => $query->insertIfAbsentAny($values))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        $pdo->exec('ALTER TABLE dblayer_claim_trust_child VALIDATE CONSTRAINT dblayer_claim_trust_ck');
        $pdo->exec('ALTER TABLE dblayer_claim_trust_child ENABLE ROW LEVEL SECURITY');
        expect(fn(): bool => $query->insertIfAbsent($values, ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class)
            ->and(fn(): bool => $query->insertIfAbsentAny($values))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        $pdo->exec('ALTER TABLE dblayer_claim_trust_child DISABLE ROW LEVEL SECURITY');
        expect($query->count())->toBe(0)
            ->and($query->insertIfAbsent($values, ['id']))->toBeTrue()
            ->and($query->insertIfAbsentAny($values))->toBeFalse();
    } finally {
        $pdo->exec('DROP TABLE IF EXISTS dblayer_claim_trust_child');
        $pdo->exec('DROP TABLE IF EXISTS dblayer_claim_trust_parent');
        $connection->disconnect();
    }
});
