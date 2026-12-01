<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Query\QueryBuilder;

it('uses cachelayer file adapter through DB facade', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);

    $removeDirectory = null;
    $removeDirectory = static function (string $directory) use (&$removeDirectory): void {
        if (!is_dir($directory)) {
            return;
        }

        $entries = scandir($directory);
        if (!is_array($entries)) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $removeDirectory($path);
                continue;
            }

            if (is_file($path)) {
                unlink($path);
            }
        }

        if (is_dir($directory)) {
            rmdir($directory);
        }
    };

    $cacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dblayer-file-cache-' . bin2hex(random_bytes(6));
    $created = mkdir($cacheDir, 0700, true);
    if ($created !== true && !is_dir($cacheDir)) {
        throw new RuntimeException('Unable to create cache directory for test.');
    }
    chmod($cacheDir, 0700);

    $perms = fileperms($cacheDir);
    if ($perms === false || (($perms & 0x0002) === 0x0002)) {
        $removeDirectory($cacheDir);

        throw new RuntimeException('Cache directory permissions cannot satisfy the file-cache security test.');
    }

    $cache = Cache::file('dblayer', $cacheDir);
    DB::setCache($cache);
    $stored = $cache->set('greeting', 'hello', 30);

    expect($stored)->toBeTrue();
    expect($cache->get('greeting'))->toBe('hello');
    expect($cache->has('greeting'))->toBeTrue();
    dblayerAssertRuntimeType($cache->exportMetrics(), 'array');
    expect(is_dir($cacheDir))->toBeTrue();

    $resolverCalls = 0;
    $first = $cache->remember('db-query-result', static function () use (&$resolverCalls): array {
        $resolverCalls++;

        return ['id' => 1, 'name' => 'cached'];
    }, 30, ['queries']);
    $second = $cache->remember('db-query-result', static function () use (&$resolverCalls): array {
        $resolverCalls++;

        return ['id' => 2, 'name' => 'unexpected'];
    }, 30, ['queries']);

    expect($first)->toBe(['id' => 1, 'name' => 'cached']);
    expect($second)->toBe($first);
    expect($resolverCalls)->toBe(1);
    expect($cache->invalidateTag('queries'))->toBeTrue();
    expect($cache->get('db-query-result'))->toBeNull();

    $cache->clear();
    DB::setCache(Cache::memory('dblayer-test'));
    $removeDirectory($cacheDir);
})->with('dblayer_drivers');

it('reuses pooled connections via pool manager helpers', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'pooled');

    $poolManager = DB::poolManager([
        'max_connections' => 2,
        'idle_timeout' => 60,
        'max_lifetime' => 3_600,
        'health_check_interval' => 1,
    ]);

    $firstId = DB::withPooledConnection(
        static function (Connection $connection): int {
            $rows = $connection->select('select 1 as ok');

            expect($rows[0]['ok'])->toBe(1);

            return spl_object_id($connection);
        },
        'pooled',
    );

    $secondId = DB::withPooledConnection(
        static fn(Connection $connection): int => spl_object_id($connection),
        'pooled',
    );

    $stats = $poolManager->getPool()->getStats();

    expect($firstId)->toBe($secondId);
    expect($stats['created'])->toBeGreaterThanOrEqual(1);
    expect($stats['reused'])->toBeGreaterThanOrEqual(1);
})->with('dblayer_drivers');

it('records query logs and profiles through logger and profiler services', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);
    $schemaDriver = dblayerConnectionDriver();
    $table = dblayerTable('observability_items');

    DB::statement(
        sprintf(
            'create table %s (
            %s,
            name %s
        )',
            $table,
            dblayerAutoIncrementPrimaryKey($schemaDriver),
            dblayerStringType($schemaDriver),
        ),
    );

    DB::table($table)->insert([
        'name' => 'alpha',
    ]);

    $logFile = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR
        . 'dblayer-log-'
        . bin2hex(random_bytes(6))
        . '.log';

    DB::enableLogger($logFile);
    DB::enableProfiler();

    DB::table($table)->select('name')->get();

    $profiles = DB::profiler()->profiles();
    $logContents = is_file($logFile) ? (string) file_get_contents($logFile) : '';
    $profileSql = strtolower(implode("\n", array_map(
        static fn(array $profile): string => $profile['sql'],
        $profiles,
    )));

    expect(count($profiles))->toBeGreaterThan(0);
    expect($profileSql)->toContain('select');
    expect($logContents)->toContain('QUERY');
    expect($logContents)->toContain('"sql"');

    DB::disableLogger();
    DB::disableProfiler();
    if (is_file($logFile)) {
        unlink($logFile);
    }
})->with('dblayer_drivers');

it('builds table repositories with normalized names and result processing', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);
    $schemaDriver = dblayerConnectionDriver();
    $table = dblayerTable('user_profiles');

    DB::statement(
        sprintf(
            'create table %s (
            %s,
            name %s,
            active integer
        )',
            $table,
            dblayerAutoIncrementPrimaryKey($schemaDriver),
            dblayerStringType($schemaDriver),
        ),
    );

    DB::table($table)->insert([
        ['name' => 'Alice', 'active' => 1],
        ['name' => 'Bob', 'active' => 0],
    ]);

    $repository = DB::repository($table);

    expect($repository->all()->count())->toBe(2);
    expect($repository->find(1)['name'] ?? null)->toBe('Alice');
    expect($repository->pluck('name'))->toBe(['Alice', 'Bob']);
    expect($repository->pluck('name', 'id'))->toBe([1 => 'Alice', 2 => 'Bob']);
    expect($repository->value('name', static function (QueryBuilder $query): void {
        $query->where('id', '=', 2);
    }))->toBe('Bob');
})->with('dblayer_drivers');

it('tracks transaction statistics through transaction manager wiring', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);
    $schemaDriver = dblayerConnectionDriver();
    $table = dblayerTable('tx_items');

    DB::statement(
        sprintf(
            'create table %s (
            %s,
            name %s
        )',
            $table,
            dblayerAutoIncrementPrimaryKey($schemaDriver),
            dblayerStringType($schemaDriver),
        ),
    );

    DB::transaction(static function (Connection $connection) use ($table): void {
        $connection->table($table)->insert(['name' => 'committed']);
    });

    try {
        DB::transaction(static function (Connection $connection) use ($table): void {
            $connection->table($table)->insert(['name' => 'rolled-back']);
            throw new RuntimeException('rollback');
        });
    } catch (Throwable) {
        // Expected rollback path.
    }

    $stats = DB::transactionStats();

    dblayerAssertRuntimeType($stats, 'array');
    expect($stats['total'] ?? 0)->toBeGreaterThanOrEqual(2);
    expect($stats['committed'] ?? 0)->toBeGreaterThanOrEqual(1);
    expect($stats['rolled_back'] ?? 0)->toBeGreaterThanOrEqual(1);
    expect(DB::table($table)->count())->toBe(1);
})->with('dblayer_drivers');
