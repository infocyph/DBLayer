<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Schema\SchemaManager;

it('fails over to a healthy replica when weighted target is unhealthy', function (string $driver): void {
    $config = dblayerRequireDriver($driver);

    if ($driver === 'sqlite') {
        $connectionConfig = [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'read_strategy' => 'weighted',
            'read_health_cooldown' => 10,
            'read' => [
                [
                    'database' => ':memory:',
                    'weight' => 1,
                ],
                [
                    'database' => '/path/that/does/not/exist/read-replica.sqlite',
                    'weight' => 1000,
                ],
            ],
        ];
    } else {
        $healthyReplica = $config;
        $healthyReplica['weight'] = 1;

        $unhealthyReplica = $config;
        $unhealthyReplica['host'] = '127.0.0.2';
        $unhealthyReplica['port'] = $driver === 'mysql' ? 65000 : 65001;
        $unhealthyReplica['weight'] = 1000;

        $connectionConfig = $config;
        $connectionConfig['read_strategy'] = 'weighted';
        $connectionConfig['read_health_cooldown'] = 10;
        $connectionConfig['read'] = [$healthyReplica, $unhealthyReplica];
    }

    DB::addConnection($connectionConfig, 'replica_weighted_failover');

    $connection = DB::connection('replica_weighted_failover');
    $rows = $connection->select('select 1 as ok');

    expect($rows)->toHaveCount(1);
    expect(dblayerTestInt($rows[0]['ok'] ?? null))->toBe(1);

    $info = $connection->getReadReplicaInfo();
    expect($info['strategy'])->toBe('weighted');
    expect($info['selected_index'] ?? null)->toBe(0);
})->with('dblayer_drivers');

it('inspects schema on the writer regardless of replica routing and fetch mode', function (): void {
    DB::addConnection([
        'driver' => 'sqlite',
        'database' => ':memory:',
        'sticky' => false,
        'read' => [['database' => ':memory:']],
    ], 'schema_writer');
    $connection = DB::connection('schema_writer');
    $connection->getPdo()->exec('CREATE TABLE writer_items (id INTEGER)');
    expect($connection->select("SELECT name FROM sqlite_master WHERE name = 'writer_items'"))->toBe([]);
    $connection->setFetchMode(PDO::FETCH_NUM);
    $schema = new SchemaManager($connection);

    expect($schema->hasTable('writer_items'))->toBeTrue()
        ->and($schema->hasColumn('writer_items', 'id'))->toBeTrue()
        ->and($schema->hasColumn('writer_items', 'missing'))->toBeFalse()
        ->and($schema->tables())->toContain('writer_items')
        ->and($connection->getFetchMode())->toBe(PDO::FETCH_NUM)
        ->and($connection->hasStickyWrite())->toBeFalse()
        ->and($connection->select("SELECT name FROM sqlite_master WHERE name = 'writer_items'"))->toBe([]);
});

it('uses the writer for repository claim lookup and read-back with sticky reads disabled', function (): void {
    $name = 'repository_claim_writer';
    $replicaPath = tempnam(sys_get_temp_dir(), 'dblayer-claim-replica-');
    if ($replicaPath === false) {
        throw new RuntimeException('Could not create a replica fixture.');
    }

    $connection = null;
    try {
        $sql = 'create table claim_items (id integer primary key, label text not null)';
        $seed = new PDO('sqlite:' . $replicaPath);
        $seed->exec($sql);
        $seed->exec("insert into claim_items values (1, 'old'), (2, 'replica only')");
        DB::addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'sticky' => false,
            'read' => [['database' => $replicaPath]],
        ], $name);
        $connection = DB::connection($name);
        $connection->getPdo()->exec($sql);
        $connection->table('claim_items')->insert(['id' => 1, 'label' => 'writer']);
        $repository = DB::repository('claim_items', $name);

        expect($repository->firstOrCreate(['id' => 1])['label'])->toBe('writer')
            ->and($repository->firstOrCreate(['id' => 2], ['label' => 'new'])['label'])->toBe('new')
            ->and($repository->updateOrCreate(['id' => 1], ['label' => 'updated'])['label'])->toBe('updated')
            ->and($repository->find(1)['label'] ?? null)->toBe('old')
            ->and($connection->transactionLevel())->toBe(0);
    } finally {
        unset($seed);
        $connection?->disconnect();
        unlink($replicaPath);
    }
});

it('routes reads to PHPForge physical replicas after primary writes replicate', function (): void {
    $replicationConnections = dblayerReplicationConnections();

    dblayerAssertRuntimeType($replicationConnections, 'array');
    expect(array_keys($replicationConnections))
        ->each->toBeIn(['mysql', 'mariadb', 'pgsql', 'mssql']);

    foreach ($replicationConnections as $driver => $topology) {
        $primaryName = 'replication_primary_' . $driver;
        $replicaName = 'replication_replica_' . $driver;
        $splitName = 'replication_split_' . $driver;
        $table = dblayerTable('replication_probe');
        $marker = bin2hex(random_bytes(8));
        $tableCreated = false;

        DB::addConnection($topology['primary'], $primaryName);

        try {
            DB::statement(
                sprintf('create table %s (id integer primary key, marker %s not null)', $table, dblayerStringType($driver, 32)),
                [],
                $primaryName,
            );
            $tableCreated = true;
            DB::table($table, $primaryName)->insert(['id' => 1, 'marker' => $marker]);

            DB::addConnection($topology['replica'], $replicaName);
            $deadline = microtime(true) + 15.0;
            do {
                try {
                    $replicatedMarker = DB::connection($replicaName)->scalar(
                        sprintf('select marker from %s where id = 1', $table),
                    );
                } catch (Throwable) {
                    $replicatedMarker = null;
                }

                if ($replicatedMarker !== $marker) {
                    usleep(100_000);
                }
            } while ($replicatedMarker !== $marker && microtime(true) < $deadline);

            expect($replicatedMarker)->toBe($marker);

            $splitConfig = $topology['primary'];
            $splitConfig['read'] = [$topology['replica']];
            $splitConfig['write'] = [$topology['primary']];
            $splitConfig['sticky'] = true;
            $splitConfig['statement_cache_enabled'] = true;
            DB::addConnection($splitConfig, $splitName);

            $splitConnection = DB::connection($splitName);
            $cache = Cache::memory('locking_replica_' . $driver);
            $splitConnection->setQueryCache($cache);
            $query = $splitConnection->table($table)->where('id', '=', 1)->cacheFor(60);

            foreach ([$query->cloneBuilder()->lockForUpdate(), $query->cloneBuilder()->sharedLock()] as $locked) {
                $materialized = $locked->get();
                $streamed = iterator_to_array($locked->stream());
                $unbuffered = iterator_to_array($locked->unbufferedStream(fetchSize: 1));

                expect($materialized)->toHaveCount(1)
                    ->and($materialized[0])->toMatchArray(['marker' => $marker])
                    ->and($streamed)->toBe($materialized)
                    ->and($unbuffered)->toBe($materialized);
            }

            expect($splitConnection->getReadReplicaInfo()['selected_index'])->toBeNull()
                ->and($splitConnection->getStats()['reads'])->toBe(6)
                ->and($splitConnection->getStats()['writes'])->toBe(0)
                ->and($splitConnection->hasStickyWrite())->toBeFalse()
                ->and($cache->exportMetrics()['array']['remember_miss'] ?? 0)->toBe(0)
                ->and($cache->exportMetrics()['array']['remember_hit'] ?? 0)->toBe(0);

            expect($splitConnection->scalar(sprintf('select marker from %s where id = 1', $table)))
                ->toBe($marker)
                ->and($splitConnection->getReadReplicaInfo()['selected_index'] ?? null)
                ->toBe(0)
                ->and(spl_object_id($splitConnection->getReadPdo()))
                ->not->toBe(spl_object_id($splitConnection->getPdo()));
        } finally {
            if ($tableCreated) {
                dblayerDropTable($table, $primaryName);
            }
        }
    }
});
