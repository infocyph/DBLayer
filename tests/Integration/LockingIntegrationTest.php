<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use PHPUnit\Framework\Assert;

it('compiles lock clauses according to each SQL dialect', function (string $driver): void {
    $connectionName = 'lock_compile_' . $driver;
    dblayerAddConnectionForDriver($driver, $connectionName);
    $schemaDriver = dblayerConnectionDriver($connectionName);

    $updateSql = strtolower(DB::table('users', $connectionName)->lockForUpdate()->toSql());
    $sharedSql = strtolower(DB::table('users', $connectionName)->sharedLock()->toSql());

    if ($schemaDriver === 'sqlite') {
        expect($updateSql)->not->toContain('for update');
        expect($updateSql)->not->toContain('share');
        expect($sharedSql)->not->toContain('for share');
        expect($sharedSql)->not->toContain('share mode');

        return;
    }

    if ($schemaDriver === 'mssql') {
        expect($updateSql)->toContain('with (updlock, rowlock)')
            ->and($sharedSql)->toContain('with (holdlock, rowlock)');

        return;
    }

    expect($updateSql)->toContain('for update');

    if (in_array($schemaDriver, ['mysql', 'mariadb'], true)) {
        expect($sharedSql)->toContain('lock in share mode');

        return;
    }

    expect($sharedSql)->toContain('for share');
})->with('dblayer_drivers');

it('executes lockForUpdate flows inside transactions on available drivers', function (string $driver): void {
    $connectionName = 'lock_runtime_' . $driver;
    dblayerAddConnectionForDriver($driver, $connectionName);
    $schemaDriver = dblayerConnectionDriver($connectionName);
    $table = dblayerTable('locked_rows');

    DB::statement(sprintf(
        'create table %s (%s, value integer)',
        $table,
        dblayerAutoIncrementPrimaryKey($schemaDriver),
    ), [], $connectionName);

    DB::table($table, $connectionName)->insert([
        'value' => 10,
    ]);

    DB::transaction(static function (Connection $connection) use ($table): void {
        $row = $connection->table($table)
            ->where('id', '=', 1)
            ->lockForUpdate()
            ->first();

        Assert::assertIsArray($row);
        Assert::assertIsNumeric($row['value']);
        expect((int) $row['value'])->toBe(10);
    }, 1, $connectionName);
})->with('dblayer_drivers');

it('surfaces write-lock contention across concurrent connections', function (string $driver): void {
    $table = 'lock_contention_' . bin2hex(random_bytes(4));

    if ($driver === 'sqlite') {
        $databaseFile = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . 'dblayer-lock-'
            . bin2hex(random_bytes(8))
            . '.sqlite';

        DB::addConnection([
            'driver' => 'sqlite',
            'database' => $databaseFile,
            'options' => [PDO::ATTR_TIMEOUT => 1],
        ], 'writer_one');

        DB::addConnection([
            'driver' => 'sqlite',
            'database' => $databaseFile,
            'options' => [PDO::ATTR_TIMEOUT => 1],
        ], 'writer_two');

        DB::statement(sprintf(
            'create table %s (%s, value integer)',
            $table,
            dblayerAutoIncrementPrimaryKey('sqlite'),
        ), [], 'writer_one');

        DB::beginTransaction('writer_one');

        try {
            DB::statement(sprintf('insert into %s (value) values (1)', $table), [], 'writer_one');
            DB::beginTransaction('writer_two');

            expect(static function () use ($table): bool {
                return DB::statement(
                    sprintf('insert into %s (value) values (2)', $table),
                    [],
                    'writer_two',
                );
            })->toThrow(ConnectionException::class);
        } finally {
            if (DB::transactionLevel('writer_two') > 0) {
                DB::rollBack('writer_two');
            }

            DB::rollBack('writer_one');
            DB::connection('writer_one')->disconnect();
            DB::connection('writer_two')->disconnect();

            if (is_file($databaseFile)) {
                unlink($databaseFile);
            }
        }

        return;
    }

    $config = dblayerRequireDriver($driver);
    DB::addConnection($config, 'writer_one');
    DB::addConnection($config, 'writer_two');
    $schemaDriver = dblayerConnectionDriver('writer_one');

    DB::statement(sprintf('drop table if exists %s', $table), [], 'writer_one');
    DB::statement(sprintf(
        'create table %s (%s, value integer)',
        $table,
        dblayerAutoIncrementPrimaryKey($schemaDriver),
    ), [], 'writer_one');
    DB::table($table, 'writer_one')->insert([
        'value' => 1,
    ]);

    DB::beginTransaction('writer_one');

    try {
        DB::table($table, 'writer_one')
            ->where('id', '=', 1)
            ->lockForUpdate()
            ->first();

        if (in_array($schemaDriver, ['mysql', 'mariadb'], true)) {
            DB::statement('set innodb_lock_wait_timeout = 1', [], 'writer_two');
        } elseif ($schemaDriver === 'mssql') {
            DB::unprepared('set lock_timeout 250', 'writer_two');

            $timeout = DB::scalar('select @@lock_timeout', [], 'writer_two');
            Assert::assertIsNumeric($timeout);
            expect((int) $timeout)->toBe(250);
        } else {
            DB::statement("set lock_timeout = '250ms'", [], 'writer_two');
        }

        expect(static function () use ($table): bool {
            return DB::statement(
                sprintf('update %s set value = value + 1 where id = 1', $table),
                [],
                'writer_two',
            );
        })->toThrow(ConnectionException::class);
    } finally {
        DB::rollBack('writer_one');
        DB::statement(sprintf('drop table if exists %s', $table), [], 'writer_one');
    }
})->with('dblayer_drivers');

it('allows concurrent SQLite readers with the default deferred transaction mode', function (): void {
    $databaseFile = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR
        . 'dblayer-readers-'
        . bin2hex(random_bytes(8))
        . '.sqlite';

    foreach (['reader_one', 'reader_two'] as $connection) {
        DB::addConnection([
            'driver' => 'sqlite',
            'database' => $databaseFile,
            'options' => [PDO::ATTR_TIMEOUT => 0],
        ], $connection);
    }

    DB::statement('create table reader_rows (id integer primary key)', [], 'reader_one');
    DB::statement('insert into reader_rows (id) values (1)', [], 'reader_one');

    try {
        DB::beginTransaction('reader_one');
        DB::beginTransaction('reader_two');

        expect(DB::scalar('select count(*) from reader_rows', [], 'reader_one'))->toBe(1)
            ->and(DB::scalar('select count(*) from reader_rows', [], 'reader_two'))->toBe(1);
    } finally {
        DB::rollBack('reader_two');
        DB::rollBack('reader_one');
        DB::connection('reader_one')->disconnect();
        DB::connection('reader_two')->disconnect();

        if (is_file($databaseFile)) {
            unlink($databaseFile);
        }
    }
});

it('does not misclassify atomic write contention and permits claims after commit or rollback', function (string $driver): void {
    $file = null;
    $config = dblayerRequireDriver($driver);
    if ($driver === 'sqlite') {
        $file = tempnam(sys_get_temp_dir(), 'dblayer-claim-lock-');
        Assert::assertIsString($file);
        $config = ['driver' => 'sqlite', 'database' => $file, 'options' => [PDO::ATTR_TIMEOUT => 1]];
    }
    DB::addConnection($config, 'claim_owner');
    DB::addConnection($config, 'claim_contender');
    $owner = DB::connection('claim_owner');
    $contender = DB::connection('claim_contender');
    $table = dblayerTable('claim_contention');
    $owner->statement(sprintf('create table %s (id integer primary key, value integer not null)', $table));

    try {
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $owner->statement("set session sql_mode = 'STRICT_TRANS_TABLES'");
            $contender->statement("set session sql_mode = 'STRICT_TRANS_TABLES'");
            $contender->statement('set innodb_lock_wait_timeout = 1');
        } elseif ($driver === 'mssql') {
            $contender->unprepared('set lock_timeout 250');
        } elseif ($driver === 'pgsql') {
            $contender->statement("set lock_timeout = '250ms'");
        }
        foreach ([true, false] as $commit) {
            $id = $commit ? 1 : 2;
            $owner->beginTransaction();
            expect($owner->table($table)->insertIfAbsent(['id' => $id, 'value' => 10], ['id']))->toBeTrue();
            expect(fn(): bool => $contender->table($table)->insertIfAbsent(['id' => $id, 'value' => 20], ['id']))
                ->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
            expect($owner->transactionLevel())->toBe(1)->and($contender->transactionLevel())->toBe(0);
            if ($commit) {
                $owner->commit();
            } else {
                $owner->rollbackTransaction();
            }
            expect($contender->table($table)->insertIfAbsent(['id' => $id, 'value' => 20], ['id']))->toBe(!$commit);
        }
        expect($contender->table($table)->orderBy('id')->pluck('value'))->toBe([10, 20]);
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollbackTransaction();
        }
        $owner->statement(sprintf('drop table if exists %s', $table));
        $owner->disconnect();
        $contender->disconnect();
        if ($file !== null && is_file($file)) {
            unlink($file);
        }
    }
})->with('dblayer_drivers');

/**
 * @param array<string,mixed> $config
 * @throws \InvalidArgumentException
 * @throws \RuntimeException
 */
function dblayerRunAtomicClaimWorker(array $config, string $table, string $directory, ReleaseHostStartBarrier $barrier, int $worker): never
{
    pcntl_alarm(20);
    try {
        $connection = new Connection(ConnectionConfig::fromArray($config), 'claim-process');
        $connection->getPdo();
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $connection->statement("set session sql_mode = 'STRICT_TRANS_TABLES'");
            $connection->statement('set innodb_lock_wait_timeout = 10');
        } elseif ($connection->getDriverName() === 'mssql') {
            $connection->unprepared('set lock_timeout 10000');
        } elseif ($connection->getDriverName() === 'pgsql') {
            $connection->statement("set statement_timeout = '10s'");
        }
        $barrier->awaitRelease($worker);
        $claimed = $connection->table($table)->insertIfAbsent(['id' => 1, 'value' => $worker + 1], ['id']);
        $connection->disconnect();
        if (file_put_contents($directory . '/result-' . $worker, json_encode(['claimed' => $claimed], JSON_THROW_ON_ERROR)) === false) {
            throw new RuntimeException('Unable to publish atomic claim outcome.');
        }
    } catch (Throwable $failure) {
        file_put_contents($directory . '/error-' . $worker, $failure::class . ': ' . $failure->getMessage());
        ReleaseHostResources::exitForkedWorker(1);
    }
    ReleaseHostResources::exitForkedWorker(0);
}

it('elects exactly one atomic claim winner across initialized independent processes', function (string $driver): void {
    $directory = sys_get_temp_dir() . '/dblayer-claim-process-' . bin2hex(random_bytes(6));
    mkdir($directory, 0700);
    $config = $driver === 'sqlite'
        ? ['driver' => 'sqlite', 'database' => $directory . '/claims.sqlite', 'options' => [PDO::ATTR_TIMEOUT => 10]]
        : dblayerRequireDriver($driver);
    $table = dblayerTable('process_claim');
    $connection = new Connection(ConnectionConfig::fromArray($config), 'claim-process');
    $connection->statement(sprintf('create table %s (id integer primary key, value integer not null)', $table));
    $connection->disconnect();
    $barrier = new ReleaseHostStartBarrier($directory, 3, 10.0);
    $pids = [];

    try {
        for ($worker = 0; $worker < 3; $worker++) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('Unable to fork atomic claim worker.');
            }
            if ($pid === 0) {
                dblayerRunAtomicClaimWorker($config, $table, $directory, $barrier, $worker);
            }
            $pids[] = $pid;
        }
        $resources = ReleaseHostResources::waitForWorkers($pids, $barrier->releaseIfReady(...));
        $pids = [];
        $errors = glob($directory . '/error-*');
        Assert::assertSame(0, $resources['worker_process_failures'], implode("\n", array_map(static fn(string $path): string => (string) file_get_contents($path), $errors === false ? [] : $errors)));
        $winners = [];
        for ($worker = 0; $worker < 3; $worker++) {
            $result = dblayerReadReleaseEvidence($directory . '/result-' . $worker);
            Assert::assertIsBool($result['claimed']);
            if ($result['claimed']) {
                $winners[] = $worker + 1;
            }
        }
        expect($winners)->toHaveCount(1)
            ->and($connection->table($table)->count())->toBe(1)
            ->and($connection->table($table)->pluck('value'))->toBe($winners);
    } finally {
        if ($pids !== []) {
            ReleaseHostResources::waitForWorkers($pids, $barrier->releaseIfReady(...));
        }
        $connection->statement(sprintf('drop table if exists %s', $table));
        $connection->disconnect();
        dblayerRemoveTestPath($directory);
    }
})->with('dblayer_drivers');
