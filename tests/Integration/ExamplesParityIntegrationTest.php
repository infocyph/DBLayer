<?php

declare(strict_types=1);

use Infocyph\ArrayKit\Array\DotNotation;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Events\Events;
use Infocyph\DBLayer\Exceptions\SecurityException;
use Infocyph\DBLayer\Query\QueryBuilder;
use Infocyph\DBLayer\Security\QueryValidator;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

it('matches bootstrap example connection setup flow', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'primary', [
        'security' => [
            'enabled' => true,
            'max_sql_length' => 8000,
            'max_params' => 500,
            'max_param_bytes' => 4096,
        ],
    ]);
    dblayerAddConnectionForDriver($driver, 'reporting');

    DB::setDefaultConnection('primary');
    $primaryDriver = dblayerConnectionDriver('primary');
    $reportingDriver = dblayerConnectionDriver('reporting');

    expect(DB::getDefaultConnection())->toBe('primary');
    expect(DB::connection()->getDriverName())->toBe($primaryDriver);
    expect(DB::connection('reporting')->getDriverName())->toBe($reportingDriver);
    expect($primaryDriver)->toBe($reportingDriver);
})->with('dblayer_drivers');

it('registers deployment profiles lazily without creating workers or database handles', function (): void {
    $poolConfig = require __DIR__ . '/../../examples/bootstrap.php';

    foreach ([
        'mysql_main' => 'mysql',
        'mysql_split' => 'mysql',
        'mysql_proxy' => 'mysql',
        'mariadb_proxy' => 'mariadb',
        'pgsql_reporting' => 'pgsql',
        'pgsql_pooler' => 'pgsql',
        'pgsql_middleware' => 'pgsql',
        'mssql_listener' => 'mssql',
        'sqlite_local' => 'sqlite',
    ] as $name => $driver) {
        expect(DB::connection($name)->isConnected())->toBeFalse()
            ->and(DB::connection($name)->getConfig()->getDriver())->toBe($driver);
    }

    foreach (['mysql_proxy', 'mariadb_proxy', 'pgsql_pooler', 'pgsql_middleware'] as $name) {
        expect(DB::connection($name)->getConfig()->hasReadConfig())->toBeFalse()
            ->and(DB::connection($name)->getConfig()->hasWriteConfig())->toBeFalse();
    }

    expect(DB::getDefaultConnection())->toBe('mysql_main')
        ->and(DB::connection('pgsql_pooler')->getConfig()->get('schema'))->toBe('public')
        ->and(DB::connection('mysql_split')->getConfig()->getReadConfigs())->toHaveCount(2)
        ->and(DB::connection('mysql_split')->getConfig()->isSticky())->toBeTrue()
        ->and(DB::connection('mssql_listener')->getConfig()->get('encrypt'))->toBeTrue()
        ->and(DB::connection('mssql_listener')->getConfig()->get('trust_server_certificate'))->toBeFalse()
        ->and($poolConfig)->toMatchArray(['min_connections' => 2, 'max_connections' => 10]);
});

it('runs the worker example with shared file handles and releases all task leases', function (): void {
    $database = tempnam(sys_get_temp_dir(), 'dblayer-worker-example-');
    if ($database === false) {
        throw new RuntimeException('Unable to create the example database.');
    }

    try {
        $process = new Process([
            PHP_BINARY,
            __DIR__ . '/../../examples/pooled_worker.php',
        ], env: ['DBLAYER_SQLITE_PATH' => $database]);
        $process->mustRun();

        $summary = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        expect($summary)->toMatchArray([
            'connection' => 'sqlite_local',
            'ready' => 2,
            'results' => [1, 1, 1],
            'active_after_tasks' => 0,
            'idle_after_tasks' => 2,
            'connections_after_drain' => 0,
        ]);
    } finally {
        unlink($database);
    }
});

it('runs the replica example with the same written rows visible on both read handles', function (): void {
    $process = new Process([PHP_BINARY, __DIR__ . '/../../examples/read_replicas.php']);
    $process->mustRun();

    expect($process->getOutput())->toContain(
        'First read row count: 1',
        'First replica index: 0',
        'Second read row count: 1',
        'Second replica index: 1',
        'Strategy: round_robin',
    );
});

it('matches chunking example flow', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);
    $schemaDriver = dblayerConnectionDriver();
    $auditTable = dblayerTable('audit_logs');

    DB::statement(sprintf(
        'create table %s (
            %s,
            action %s,
            created_at %s
        )',
        $auditTable,
        dblayerAutoIncrementPrimaryKey($schemaDriver),
        dblayerStringType($schemaDriver),
        dblayerDateTimeType($schemaDriver),
    ));

    $today = date('Y-m-d H:i:s');

    foreach (range(1, 5) as $index) {
        DB::table($auditTable)->insert([
            'action' => 'event-' . $index,
            'created_at' => $today,
        ]);
    }

    $pages = [];
    DB::table($auditTable)
        ->orderBy('id')
        ->chunk(2, static function (array $rows, int $page) use (&$pages): bool {
            $pages[$page] = array_column($rows, 'id');

            return true;
        });

    expect($pages)->toBe([
        1 => [1, 2],
        2 => [3, 4],
        3 => [5],
    ]);

    $chunkByIdPages = [];
    DB::table($auditTable)
        ->where('created_at', '>=', date('Y-m-d 00:00:00'))
        ->chunkById(
            2,
            static function (array $rows, int $page) use (&$chunkByIdPages): bool {
                $chunkByIdPages[$page] = array_column($rows, 'id');

                return true;
            },
            'id',
        );

    expect($chunkByIdPages)->toBe([
        1 => [1, 2],
        2 => [3, 4],
        3 => [5],
    ]);
})->with('dblayer_drivers');

it('matches filtering example flow', function (string $driver, bool $activeOnly, ?string $role, ?string $search, array $expected): void {
    dblayerAddConnectionForDriver($driver);
    $schemaDriver = dblayerConnectionDriver();
    $usersTable = dblayerTable('users');

    DB::statement(sprintf(
        'create table %s (
            %s,
            name %s,
            email %s,
            role %s,
            active integer,
            deleted_at %s
        )',
        $usersTable,
        dblayerAutoIncrementPrimaryKey($schemaDriver),
        dblayerStringType($schemaDriver),
        dblayerStringType($schemaDriver),
        dblayerStringType($schemaDriver),
        dblayerDateTimeType($schemaDriver),
    ));

    DB::table($usersTable)->insert([
        ['name' => 'alice', 'email' => 'alice@example.com', 'role' => 'admin', 'active' => 1, 'deleted_at' => null],
        ['name' => 'alina', 'email' => 'alina@example.com', 'role' => 'admin', 'active' => 0, 'deleted_at' => null],
        ['name' => 'bob', 'email' => 'bob@example.com', 'role' => 'editor', 'active' => 1, 'deleted_at' => null],
        ['name' => 'alicia', 'email' => 'alicia@example.com', 'role' => 'admin', 'active' => 1, 'deleted_at' => '2024-01-01 00:00:00'],
    ]);

    $filters = [
        'search' => $search,
        'activeOnly' => $activeOnly,
        'role' => $role,
    ];

    $query = DB::table($usersTable)
        ->select(['id', 'name', 'email', 'role', 'active'])
        ->whereNull('deleted_at');

    $query = $query->when(
        $filters['activeOnly'],
        static function (QueryBuilder $q): void {
            $q->where('active', '=', 1);
        },
    );

    $query = $query->when(
        $filters['role'] !== null,
        static function (QueryBuilder $q) use ($filters): void {
            $q->where('role', '=', $filters['role']);
        },
    );

    $query = $query->when(
        isset($filters['search']) && $filters['search'] !== '',
        static function (QueryBuilder $q) use ($filters): void {
            $term = '%' . ($filters['search'] ?? '') . '%';

            $q->where(static function (QueryBuilder $inner) use ($term): void {
                $inner
                    ->where('name', 'like', $term)
                    ->orWhere('email', 'like', $term);
            });
        },
    );

    $rows = $query
        ->orderBy('id', 'desc')
        ->forPage(page: 1, perPage: 20)
        ->get();

    expect(array_column($rows, 'email'))->toBe($expected);
})->with('dblayer_drivers')->with([
    [true, 'admin', 'ali', ['alice@example.com']],
    [false, null, null, ['bob@example.com', 'alina@example.com', 'alice@example.com']],
    [true, null, '', ['bob@example.com', 'alice@example.com']],
]);

it('matches multi connections example flow', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'main');
    dblayerAddConnectionForDriver($driver, 'reporting');
    $mainDriver = dblayerConnectionDriver('main');
    $reportingDriver = dblayerConnectionDriver('reporting');
    $usersTable = dblayerTable('users');
    $eventsTable = dblayerTable('user_events');

    DB::statement(sprintf(
        'create table %s (%s, email %s)',
        $usersTable,
        dblayerAutoIncrementPrimaryKey($mainDriver),
        dblayerStringType($mainDriver),
    ), [], 'main');

    DB::statement(sprintf(
        'create table %s (
            %s,
            user_id integer,
            event %s,
            occurred_at %s
        )',
        $eventsTable,
        dblayerAutoIncrementPrimaryKey($reportingDriver),
        dblayerStringType($reportingDriver),
        dblayerDateTimeType($reportingDriver),
    ), [], 'reporting');

    DB::table($usersTable, 'main')->insert([
        'email' => 'hasan@example.com',
    ]);

    DB::table($eventsTable, 'reporting')->insert([
        ['user_id' => 1, 'event' => 'signup', 'occurred_at' => '2025-01-01 00:00:00'],
        ['user_id' => 1, 'event' => 'login', 'occurred_at' => '2025-01-02 00:00:00'],
    ]);

    $main = DB::connection('main');

    $user = $main->table($usersTable)
        ->where('email', '=', 'hasan@example.com')
        ->first();

    Assert::assertIsArray($user);

    $events = DB::table($eventsTable, 'reporting')
        ->where('user_id', '=', $user['id'])
        ->orderBy('occurred_at', 'desc')
        ->limit(50)
        ->get();

    expect(array_column($events, 'event'))->toBe(['login', 'signup']);
})->with('dblayer_drivers');

it('matches transactions example flow', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'main');
    DB::setDefaultConnection('main');
    $schemaDriver = dblayerConnectionDriver('main');
    $ordersTable = dblayerTable('orders');
    $orderItemsTable = dblayerTable('order_items');
    $usersTable = dblayerTable('users');
    $walletsTable = dblayerTable('wallets');
    $walletMovementsTable = dblayerTable('wallet_movements');

    DB::statement(sprintf(
        'create table %s (
            %s,
            user_id integer,
            status %s,
            total integer,
            created_at %s
        )',
        $ordersTable,
        dblayerAutoIncrementPrimaryKey($schemaDriver),
        dblayerStringType($schemaDriver),
        dblayerDateTimeType($schemaDriver),
    ));
    DB::statement(sprintf(
        'create table %s (
            %s,
            order_id integer,
            sku %s,
            qty integer,
            unit_price integer
        )',
        $orderItemsTable,
        dblayerAutoIncrementPrimaryKey($schemaDriver),
        dblayerStringType($schemaDriver),
    ));
    DB::statement(sprintf(
        'create table %s (
            id integer primary key,
            last_order_at %s
        )',
        $usersTable,
        dblayerDateTimeType($schemaDriver),
    ));
    DB::statement(sprintf(
        'create table %s (
            user_id integer primary key,
            balance integer
        )',
        $walletsTable,
    ));
    DB::statement(sprintf(
        'create table %s (
            %s,
            user_id integer,
            amount integer,
            reason %s,
            created_at %s
        )',
        $walletMovementsTable,
        dblayerAutoIncrementPrimaryKey($schemaDriver),
        dblayerStringType($schemaDriver),
        dblayerDateTimeType($schemaDriver),
    ));

    DB::table($usersTable)->insert([
        'id' => 42,
        'last_order_at' => null,
    ]);
    DB::table($walletsTable)->insert([
        'user_id' => 42,
        'balance' => 5000,
    ]);

    $orderId = DB::transaction(
        static function (Connection $conn) use ($ordersTable, $orderItemsTable, $usersTable): string {
            $orderId = $conn->table($ordersTable)->insertGetId([
                'user_id' => 42,
                'status' => 'pending',
                'total' => 1999,
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            $conn->table($orderItemsTable)->insert([
                'order_id' => $orderId,
                'sku' => 'SKU-123',
                'qty' => 1,
                'unit_price' => 1999,
            ]);

            $conn->table($usersTable)
                ->where('id', '=', 42)
                ->update(['last_order_at' => date('Y-m-d H:i:s')]);

            return $orderId;
        },
    );

    expect(dblayerTestInt($orderId))->toBeGreaterThan(0);
    expect(DB::table($orderItemsTable)->count())->toBe(1);

    $main = DB::connection('main');

    $walletResult = $main->transaction(
        static function (Connection $conn) use ($walletsTable, $walletMovementsTable): bool {
            $currentBalance = dblayerTestInt($conn->table($walletsTable)
                ->where('user_id', '=', 42)
                ->value('balance'));

            $conn->table($walletsTable)
                ->where('user_id', '=', 42)
                ->update(['balance' => $currentBalance - 1999]);

            $conn->table($walletMovementsTable)->insert([
                'user_id' => 42,
                'amount' => -1999,
                'reason' => 'order_payment',
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            return true;
        },
    );

    expect($walletResult)->toBeTrue();
    expect(dblayerTestInt(DB::table($walletsTable)->where('user_id', '=', 42)->value('balance')))->toBe(3001);
    expect(DB::table($walletMovementsTable)->count())->toBe(1);
})->with('dblayer_drivers');

it('matches read replicas example flow', function (string $driver): void {
    $baseConfig = dblayerRequireDriver($driver);

    if ($driver === 'sqlite') {
        $connectionConfig = [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'read_strategy' => 'round_robin',
            'read' => [
                ['database' => ':memory:'],
                ['database' => ':memory:'],
            ],
        ];
    } else {
        $replicaA = $baseConfig;
        $replicaB = $baseConfig;

        $connectionConfig = $baseConfig;
        $connectionConfig['read_strategy'] = 'round_robin';
        $connectionConfig['read'] = [$replicaA, $replicaB];
    }

    DB::addConnection($connectionConfig, 'replicas');

    $connection = DB::connection('replicas');

    $connection->select('select 1');
    $first = $connection->getReadReplicaInfo()['selected_index'] ?? null;

    $connection->reconnect(false);
    $connection->select('select 1');

    $info = $connection->getReadReplicaInfo();
    $second = $info['selected_index'] ?? null;

    expect($info['strategy'])->toBe('round_robin');
    expect($first)->not->toBeNull();
    expect($second)->not->toBeNull();
})->with('dblayer_drivers');

it('matches helpers and security example flow', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);

    $rows = DB::select('select 1 as ok');
    expect(dblayerTestInt($rows[0]['ok'] ?? null))->toBe(1);

    Events::forgetAll();

    $payload = [];
    DotNotation::set($payload, 'profile.name', 'Alice');

    expect(DotNotation::get($payload, 'profile.name', 'unknown'))->toBe('Alice');

    $dispatched = 0;
    $listener = static function () use (&$dispatched): void {
        $dispatched++;
    };

    Events::listen('custom.event', $listener);
    Events::dispatch('custom.event');
    Events::forget('custom.event', $listener);
    Events::dispatch('custom.event');

    expect($dispatched)->toBe(1);

    $validator = new QueryValidator();

    expect(static function () use ($validator): void {
        $validator->detectSqlInjection(
            'select * from users where name = "x" or 1=1 union select password from admins',
        );
    })->toThrow(SecurityException::class);
})->with('dblayer_drivers');

it('runs the complete table repository example', function (): void {
    $process = new Process([
        PHP_BINARY,
        __DIR__ . '/../../examples/complete_repository.php',
    ]);
    $process->mustRun();

    $summary = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    Assert::assertIsArray($summary);

    expect($summary['created_post_id'])->toBe(1)
        ->and($summary['eager_loaded_posts'])->toBe(1)
        ->and($summary['optimistic_update'])->toBeTrue()
        ->and($summary['page_items'])->toBe(1)
        ->and($summary['temporarily_trashed'])->toBe(1)
        ->and($summary['pruned_stale_rows'])->toBe(1)
        ->and($summary['raw_count'])->toBe(1)
        ->and($summary['events'] ?? [])->toContain(
            'bulk-update-finished',
            'committed:bulk_update',
        );
});

it('runs the inherited model-binding example with explicit persistence', function (): void {
    $process = new Process([PHP_BINARY, __DIR__ . '/../../examples/model_binding.php']);
    $process->mustRun();
    $summary = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    Assert::assertIsArray($summary);
    expect($summary['bound'])->toMatchArray(['user_key' => 'user-42', 'name' => 'Alice Updated', 'active' => true])
        ->and($summary['deleted'])->toBeTrue()->and($summary['missing'])->toBeTrue();
});

it('keeps examples and integration coverage in sync', function (): void {
    $exampleFiles = glob(__DIR__ . '/../../examples/*.php');
    \PHPUnit\Framework\Assert::assertIsArray($exampleFiles);
    $exampleNames = array_map(
        static fn(string $path): string => basename($path),
        $exampleFiles,
    );
    sort($exampleNames);

    $coverageMap = [
        'bootstrap.php' => ['ExamplesParityIntegrationTest.php', 'ReleaseRunwireHarnessTest.php'],
        'chunking.php' => ['ExamplesParityIntegrationTest.php'],
        'complete_repository.php' => [
            'ExamplesParityIntegrationTest.php',
            'RepositoryEvolutionIntegrationTest.php',
        ],
        'crud.php' => [
            'CrudIntegrationTest.php',
            'AdvancedQueryFeaturesIntegrationTest.php',
            'PlanV2CriticalRegressionTest.php',
        ],
        'cross_driver_matrix.php' => ['CrossDriverMatrixIntegrationTest.php'],
        'filtering.php' => ['ExamplesParityIntegrationTest.php'],
        'helpers_and_security.php' => ['ExamplesParityIntegrationTest.php'],
        'locking.php' => ['LockingIntegrationTest.php'],
        'model_binding.php' => ['ExamplesParityIntegrationTest.php', 'TableRepositoryBindingIntegrationTest.php'],
        'multi_connections.php' => [
            'ExamplesParityIntegrationTest.php',
            'PrefixAndNamedConnectionIntegrationTest.php',
        ],
        'observability.php' => ['ObservabilityIntegrationTest.php'],
        'pooled_worker.php' => ['ExamplesParityIntegrationTest.php', 'ReleaseRunwireHarnessTest.php'],
        'read_replicas.php' => [
            'ExamplesParityIntegrationTest.php',
            'ReplicaStrategiesIntegrationTest.php',
            'PoolStickyReplicaStressIntegrationTest.php',
        ],
        'relation_loading.php' => [
            'RelationLoaderIntegrationTest.php',
            'RelationLoaderEdgeCasesIntegrationTest.php',
            'ReleaseRepositoryHarnessTest.php',
        ],
        'restored_modules.php' => [
            'RestoredModulesIntegrationTest.php',
            'ModernizationIntegrationTest.php',
            'InstanceQueryCacheIntegrationTest.php',
        ],
        'schema_migrations.php' => [
            'SchemaMigrationIntegrationTest.php',
            'MigrationEdgeCasesIntegrationTest.php',
            'SchemaResetDependenciesIntegrationTest.php',
            'SchemaSemanticQualificationTest.php',
            'PinnedSchemaReadIntegrationTest.php',
            'SeedRunnerEdgeCasesIntegrationTest.php',
        ],
        'transactions.php' => ['TransactionIntegrationTest.php', 'StatementFailureCleanupTest.php'],
    ];

    $mappedExamples = array_keys($coverageMap);
    sort($mappedExamples);

    expect($mappedExamples)->toBe($exampleNames);

    $integrationFiles = glob(__DIR__ . '/*.php');
    \PHPUnit\Framework\Assert::assertIsArray($integrationFiles);
    $integrationNames = array_map(
        static fn(string $path): string => basename($path),
        $integrationFiles,
    );
    sort($integrationNames);

    $mappedTests = [];
    foreach ($coverageMap as $tests) {
        foreach ($tests as $testFile) {
            $mappedTests[$testFile] = true;
        }
    }

    $mappedTestNames = array_keys($mappedTests);
    sort($mappedTestNames);

    expect($mappedTestNames)->toBe($integrationNames);
});
