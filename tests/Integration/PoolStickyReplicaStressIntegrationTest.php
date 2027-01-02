<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Schema\SchemaManager;

it('handles pooled load with sticky reads and replica failover', function (string $driver): void {
    $connectionName = 'stress_pool_replica_' . $driver;
    $sqliteFile = null;

    if ($driver === 'sqlite') {
        $sqliteFile = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . 'dblayer-stress-'
            . bin2hex(random_bytes(8))
            . '.sqlite';

        $config = [
            'driver' => 'sqlite',
            'database' => $sqliteFile,
            'sticky' => true,
            'read_strategy' => 'weighted',
            'read' => [
                ['database' => $sqliteFile, 'weight' => 1],
            ],
            'write' => [
                ['database' => $sqliteFile],
            ],
        ];
    } else {
        $base = dblayerRequireDriver($driver);
        $invalidReplica = $base;
        $invalidReplica['host'] = '203.0.113.1';
        $invalidReplica['port'] = $driver === 'mysql' ? 3307 : 55432;

        $config = $base;
        $config['sticky'] = true;
        $config['read_strategy'] = 'weighted';
        $config['read'] = [
            array_merge($invalidReplica, ['weight' => 10]),
            array_merge($base, ['weight' => 1]),
        ];
        $config['write'] = [$base];
    }

    DB::addConnection($config, $connectionName);

    $poolManager = DB::poolManager([
        'max_connections' => 3,
        'idle_timeout' => 60,
        'max_lifetime' => 3_600,
        'health_check_interval' => 1,
    ]);

    $schemaDriver = dblayerConnectionDriver($connectionName);
    $table = dblayerTable('stress_items');

    DB::statement(
        sprintf(
            'create table %s (%s, marker %s)',
            $table,
            dblayerAutoIncrementPrimaryKey($schemaDriver),
            dblayerStringType($schemaDriver, 128),
        ),
        [],
        $connectionName,
    );

    DB::table($table, $connectionName)->insert(['marker' => 'seed']);

    $connectionIds = [];
    $previousCount = 1;

    for ($iteration = 1; $iteration <= 30; $iteration++) {
        $result = DB::withPooledConnection(
            static function (Connection $connection) use ($iteration, $table): array {
                $connection->select('select 1');

                if ($iteration % 4 === 0) {
                    $connection->table($table)->insert(['marker' => 'm' . $iteration]);
                }

                return [
                    'id' => spl_object_id($connection->getPdo()),
                    'count' => dblayerTestInt($connection->scalar(sprintf('select count(*) from %s', $table))),
                ];
            },
            $connectionName,
        );

        \PHPUnit\Framework\Assert::assertIsArray($result);
        $connectionIds[] = dblayerTestInt($result['id'] ?? null);
        $currentCount = dblayerTestInt($result['count'] ?? null);
        expect($currentCount)->toBeGreaterThanOrEqual($previousCount);
        $previousCount = $currentCount;
    }

    $stats = $poolManager->getPool()->getStats();

    expect(count(array_unique($connectionIds)))->toBeLessThanOrEqual(3);
    expect((int) ($stats['created'] ?? 0))->toBeGreaterThanOrEqual(1);
    expect((int) ($stats['reused'] ?? 0))->toBeGreaterThan(0);

    $connection = DB::connection($connectionName);
    $connection->disconnect();
    $writePdoBefore = $connection->getPdo();

    $connection->select('select 1');

    if ($driver !== 'sqlite') {
        $replicaInfo = $connection->getReadReplicaInfo();
        expect($replicaInfo['selected_index'] ?? null)->toBe(1);
    }

    $connection->table($table)->insert(['marker' => 'sticky-check']);

    $readPdoAfter = $connection->getReadPdo();

    expect(spl_object_id($readPdoAfter))->toBe(spl_object_id($connection->getPdo()));
    expect(spl_object_id($writePdoBefore))->toBe(spl_object_id($connection->getPdo()));

    $connection->disconnect();
    $poolManager->getPool()->closeAll();

    unset($sqliteFile);
})->with('dblayer_drivers');

it('restores MySQL-family writer constraint enforcement when a pooled handle is reused', function (string $driver): void {
    $name = 'integrity_pool_' . $driver;
    dblayerAddConnectionForDriver($driver, $name);
    $manager = DB::poolManager(['max_connections' => 1]);
    $first = $manager->checkout($name);
    $connection = $first->connection();
    $pdo = $connection->getPdo();
    $expected = ['foreignKeyChecks' => true, 'checkConstraints' => $driver === 'mariadb' ? true : null, 'uniqueChecks' => true, 'originTriggers' => null];
    try {
        expect((new SchemaManager($connection))->inspectSessionIntegrity())->toBe($expected);
        $pdo->exec('SET SESSION foreign_key_checks = 0, SESSION unique_checks = 0');
        if ($driver === 'mariadb') {
            $pdo->exec('SET SESSION check_constraint_checks = 0');
        }
        expect((new SchemaManager($connection))->inspectSessionIntegrity())->toBe([
            'foreignKeyChecks' => false, 'checkConstraints' => $driver === 'mariadb' ? false : null, 'uniqueChecks' => false, 'originTriggers' => null,
        ]);
    } finally {
        $first->release();
    }
    $second = $manager->checkout($name);
    try {
        expect($second->connection()->getPdo())->toBe($pdo)
            ->and((new SchemaManager($second->connection()))->inspectSessionIntegrity())->toBe($expected);
    } finally {
        $second->release();
        $manager->getPool()->closeAll();
    }
})->with(['mysql', 'mariadb']);

it('restores PostgreSQL origin trigger enforcement when a pooled writer is reused', function (): void {
    $name = 'integrity_pool_pgsql';
    dblayerAddConnectionForDriver('pgsql', $name);
    $manager = DB::poolManager(['max_connections' => 1]);
    $first = $manager->checkout($name);
    $connection = $first->connection();
    $pdo = $connection->getPdo();
    try {
        expect((new SchemaManager($connection))->inspectSessionIntegrity()['originTriggers'])->toBeTrue();
        $pdo->exec("SET SESSION session_replication_role = 'replica'");
        expect((new SchemaManager($connection))->inspectSessionIntegrity()['originTriggers'])->toBeFalse();
    } finally {
        $first->release();
    }
    $second = $manager->checkout($name);
    try {
        expect($second->connection()->getPdo())->toBe($pdo)
            ->and((new SchemaManager($second->connection()))->inspectSessionIntegrity()['originTriggers'])->toBeTrue();
    } finally {
        $second->release();
        $manager->getPool()->closeAll();
    }
});

it('discards a pooled native writer when its session baseline changes', function (string $driver, string $mutation): void {
    $name = 'pool_session_drift_' . $driver;
    dblayerAddConnectionForDriver($driver, $name);
    $manager = DB::poolManager(['max_connections' => 1]);
    $first = $manager->checkout($name);
    $original = $first->connection();
    $pdo = $original->getPdo();

    try {
        $pdo->exec($mutation);
    } finally {
        $first->release();
    }

    $second = $manager->checkout($name);
    try {
        expect($second->connection())->not->toBe($original)
            ->and($second->connection()->getPdo())->not->toBe($pdo)
            ->and($second->connection()->scalar('SELECT 1'))->toBeIn([1, '1']);
    } finally {
        $second->release();
        $manager->getPool()->closeAll();
    }
})->with([
    ['mysql', 'SET SESSION autocommit = 0'],
    ['mariadb', "SET SESSION time_zone = '+03:00'"],
    ['pgsql', "SET SESSION search_path TO pg_catalog"],
    ['mssql', 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE'],
]);

it('discards a pooled wrapper when an independent reader has session drift or an open transaction', function (string $driver): void {
    $name = 'pool_reader_drift_' . $driver;
    $base = dblayerRequireDriver($driver);
    $config = array_replace($base, ['read' => [$base], 'sticky' => false]);
    DB::addConnection($config, $name);
    $manager = DB::poolManager(['max_connections' => 1]);
    $first = $manager->checkout($name);
    $original = $first->connection();
    $writer = $original->getPdo();
    $reader = $original->getReadPdo();

    try {
        expect($reader)->not->toBe($writer);
        $reader->exec($driver === 'pgsql' ? "SET SESSION search_path TO pg_catalog" : "SET SESSION time_zone = '+03:00'");
    } finally {
        $first->release();
    }

    $second = $manager->checkout($name);
    $replacement = $second->connection();
    $newReader = $replacement->getReadPdo();
    try {
        expect($replacement)->not->toBe($original)
            ->and($newReader)->not->toBe($reader)
            ->and($replacement->scalar('SELECT 1'))->toBeIn([1, '1']);
        $newReader->beginTransaction();
    } finally {
        $second->release();
    }
    $third = $manager->checkout($name);
    try {
        expect($third->connection())->not->toBe($replacement)
            ->and($third->connection()->getReadPdo()->inTransaction())->toBeFalse();
    } finally {
        $third->release();
        $manager->getPool()->closeAll();
    }
})->with(['mysql', 'mariadb', 'pgsql']);

it('discards PostgreSQL pooled sessions with remaining temporary relations or advisory locks', function (string $mutation): void {
    $name = 'pool_pgsql_local_state';
    dblayerAddConnectionForDriver('pgsql', $name);
    $manager = DB::poolManager(['max_connections' => 1]);
    $first = $manager->checkout($name);
    $original = $first->connection();
    $pdo = $original->getPdo();

    try {
        $pdo->exec($mutation);
    } finally {
        $first->release();
    }

    $second = $manager->checkout($name);
    try {
        expect($second->connection())->not->toBe($original)
            ->and($second->connection()->getPdo())->not->toBe($pdo)
            ->and($second->connection()->scalar('SELECT 1'))->toBeIn([1, '1']);
    } finally {
        $pdo->exec('SELECT pg_advisory_unlock_all()');
        $pdo->exec('DROP TABLE IF EXISTS pg_temp.pool_local_rows');
        $second->release();
        $manager->getPool()->closeAll();
    }
})->with([
    'CREATE TEMP TABLE pool_local_rows (id INTEGER)',
    'SELECT pg_advisory_lock(721634589)',
]);

it('discards MariaDB pooled sessions retaining native temporary tables', function (): void {
    $name = 'pool_mariadb_local_state';
    dblayerAddConnectionForDriver('mariadb', $name);
    $manager = DB::poolManager(['max_connections' => 1]);
    $first = $manager->checkout($name);
    $original = $first->connection();
    $pdo = $original->getPdo();

    try {
        $pdo->exec('CREATE TEMPORARY TABLE pool_local_rows (id INTEGER)');
    } finally {
        $first->release();
    }

    $second = $manager->checkout($name);
    try {
        expect($second->connection())->not->toBe($original)
            ->and($second->connection()->getPdo())->not->toBe($pdo)
            ->and($second->connection()->scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_type = 'TEMPORARY'"))->toBeIn([0, '0']);
    } finally {
        $pdo->exec('DROP TEMPORARY TABLE IF EXISTS pool_local_rows');
        $second->release();
        $manager->getPool()->closeAll();
    }
});

it('retains a clean pooled network writer across repeated leases', function (string $driver): void {
    $name = 'pool_native_identity_' . $driver;
    dblayerAddConnectionForDriver($driver, $name);
    $manager = DB::poolManager(['max_connections' => 1]);
    $first = $manager->checkout($name);
    $connection = $first->connection();
    $pdo = $connection->getPdo();
    $sql = match ($driver) {
        'mysql', 'mariadb' => 'SELECT CONNECTION_ID()',
        'pgsql' => 'SELECT pg_backend_pid()',
        'mssql' => 'SELECT @@SPID',
        default => throw new LogicException('Unexpected network driver.'),
    };
    $identity = serialize($connection->scalar($sql));
    expect($identity)->not->toBe(serialize(null));
    $first->release();

    $second = $manager->checkout($name);
    try {
        expect($second->connection())->not->toBe($connection)
            ->and($second->connection()->getPdo())->toBe($pdo)
            ->and(serialize($second->connection()->scalar($sql)))->toBe($identity);
    } finally {
        $second->release();
        $manager->getPool()->closeAll();
    }
})->with(['mysql', 'mariadb', 'pgsql', 'mssql']);
