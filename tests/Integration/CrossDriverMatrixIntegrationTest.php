<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\DB;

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

    expect((int) DB::table($table)->count())->toBe(1);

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

    expect((int) DB::table($table)->count())->toBe(1);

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
