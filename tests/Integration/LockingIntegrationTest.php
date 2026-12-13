<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Events\DatabaseEvents\QueryExecuted;
use Infocyph\DBLayer\Events\DatabaseEvents\QueryExecuting;
use Infocyph\DBLayer\Events\Events;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Exceptions\QueryException;
use Infocyph\DBLayer\Query\QueryBuilder;
use PHPUnit\Framework\Assert;

it('compiles lock clauses according to each SQL dialect', function (string $driver): void {
    $connectionName = 'lock_compile_' . $driver;
    dblayerAddConnectionForDriver($driver, $connectionName);
    $schemaDriver = dblayerConnectionDriver($connectionName);

    if ($schemaDriver === 'sqlite') {
        expect(fn(): string => DB::table('users', $connectionName)->lockForUpdate()->toSql())->toThrow(LogicException::class, 'does not support row-level lock')
            ->and(fn(): string => DB::table('users', $connectionName)->sharedLock()->toSql())->toThrow(LogicException::class, 'does not support row-level lock');

        return;
    }
    $updateSql = strtolower(DB::table('users', $connectionName)->lockForUpdate()->toSql());
    $sharedSql = strtolower(DB::table('users', $connectionName)->sharedLock()->toSql());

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

    if ($schemaDriver === 'sqlite') {
        DB::transaction(static function (Connection $connection) use ($table): void {
            expect(fn(): mixed => $connection->table($table)->lockForUpdate()->first())->toThrow(LogicException::class)
                ->and(fn(): array => $connection->table($table)->sharedLock()->get())->toThrow(LogicException::class);
            expect($connection->table($table)->count())->toBe(1);
        }, 1, $connectionName);

        return;
    }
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

it('reserves SQLite write ownership at native immediate transaction begin', function (): void {
    $config = ['driver' => 'sqlite', 'database' => ':memory:', 'transaction_mode' => 'immediate'];
    if (!defined('Pdo\\Sqlite::ATTR_TRANSACTION_MODE')) {
        expect(fn(): ConnectionConfig => ConnectionConfig::fromArray($config))->toThrow(ConnectionException::class, 'requires PHP 8.5');
        return;
    }
    $file = tempnam(sys_get_temp_dir(), 'dblayer-immediate-');
    Assert::assertIsString($file);
    $config['database'] = $file;
    $config['options'] = [PDO::ATTR_TIMEOUT => 0];
    $owner = new Connection(ConnectionConfig::fromArray($config), 'immediate_owner');
    $contender = new Connection(ConnectionConfig::fromArray($config), 'immediate_contender');

    try {
        $owner->statement('CREATE TABLE reserved_rows (id INTEGER PRIMARY KEY)');
        $contender->getPdo();
        $owner->begin();
        expect($owner->managedTransactionLevel())->toBe(1)
            ->and($owner->getPdo()->inTransaction())->toBeTrue();
        expect(fn() => $contender->begin())->toThrow(PDOException::class)
            ->and($contender->managedTransactionLevel())->toBe(0)
            ->and($contender->getPdo()->inTransaction())->toBeFalse();
        $owner->table('reserved_rows')->insert(['id' => 1]);
        $owner->commitTransaction();
        $contender->transaction(static function (Connection $active): void {
            $active->table('reserved_rows')->insert(['id' => 2]);
        });
        expect($owner->table('reserved_rows')->orderBy('id')->pluck('id'))->toBe([1, 2]);
    } finally {
        $owner->disconnect();
        $contender->disconnect();
        unlink($file);
    }
});

it('holds an exclusive SQLite reader barrier in rollback journal mode', function (): void {
    $config = ['driver' => 'sqlite', 'database' => ':memory:', 'transaction_mode' => 'exclusive'];
    if (!defined('Pdo\\Sqlite::ATTR_TRANSACTION_MODE')) {
        expect(fn(): ConnectionConfig => ConnectionConfig::fromArray($config))->toThrow(ConnectionException::class, 'requires PHP 8.5');
        return;
    }
    $file = tempnam(sys_get_temp_dir(), 'dblayer-exclusive-');
    Assert::assertIsString($file);
    $config['database'] = $file;
    $config['options'] = [PDO::ATTR_TIMEOUT => 0];
    $owner = new Connection(ConnectionConfig::fromArray($config), 'exclusive_owner');
    $reader = new Connection(ConnectionConfig::fromArray(array_replace($config, ['transaction_mode' => 'deferred'])), 'exclusive_reader');

    try {
        $owner->statement('CREATE TABLE exclusive_rows (id INTEGER PRIMARY KEY)');
        $owner->statement('INSERT INTO exclusive_rows (id) VALUES (1)');
        $journal = $owner->getPdo()->query('PRAGMA journal_mode = DELETE');
        Assert::assertInstanceOf(PDOStatement::class, $journal);
        try {
            expect($journal->fetchColumn())->toBe('delete');
        } finally {
            $journal->closeCursor();
        }
        expect($reader->scalar('SELECT COUNT(*) FROM exclusive_rows'))->toBe(1);
        $owner->begin();
        try {
            expect(fn(): mixed => $reader->scalar('SELECT COUNT(*) FROM exclusive_rows'))->toThrow(ConnectionException::class);
            expect($owner->managedTransactionLevel())->toBe(1)
                ->and($owner->getPdo()->inTransaction())->toBeTrue();
        } finally {
            $owner->rollbackTransaction();
        }
        expect($reader->scalar('SELECT COUNT(*) FROM exclusive_rows'))->toBe(1)
            ->and($owner->managedTransactionLevel())->toBe(0);
    } finally {
        $owner->disconnect();
        $reader->disconnect();
        unlink($file);
    }
});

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

it('elects exactly one atomic claim winner across initialized independent processes', function (string $driver, string $mode): void {
    $directory = sys_get_temp_dir() . '/dblayer-claim-process-' . bin2hex(random_bytes(6));
    mkdir($directory, 0700);
    $config = $driver === 'sqlite'
        ? ['driver' => 'sqlite', 'database' => $directory . '/claims.sqlite', 'options' => [PDO::ATTR_TIMEOUT => 10]]
        : dblayerRequireDriver($driver);
    $table = 'dblayer_process_claim';
    $connection = new Connection(ConnectionConfig::fromArray($config), 'claim-process');
    $schema = $mode !== 'integer' ? 'id integer primary key, token varchar(64) not null unique, value integer not null' : 'id integer primary key, value integer not null';
    $connection->statement(sprintf('create table %s (%s)', $table, $schema));
    $connection->disconnect();
    $barrier = new ReleaseHostStartBarrier($directory, 3, 10.0);
    $pids = [];

    try {
        Assert::assertNotFalse(file_put_contents($directory . '/config.json', json_encode($config, JSON_THROW_ON_ERROR)));
        chmod($directory . '/config.json', 0600);
        for ($worker = 0; $worker < 3; $worker++) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('Unable to fork atomic claim worker.');
            }
            if ($pid === 0) {
                if (!chdir($directory)) {
                    ReleaseHostResources::exitForkedWorker(1);
                }
                pcntl_exec(PHP_BINARY, [__DIR__ . '/../Fixtures/atomic-claim-worker.php', (string) $worker, $mode]);
                ReleaseHostResources::exitForkedWorker(1);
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
})->with('dblayer_drivers')->with(['integer', 'text', 'any']);

it('propagates structured child lock intent without contaminating later compilations', function (string $driver): void {
    $name = 'nested_lock_compile_' . $driver;
    dblayerAddConnectionForDriver($driver, $name);
    $compiler = DB::connection($name)->getCompiler();
    $child = DB::table('users', $name)->lockForUpdate();
    $derived = DB::table('users', $name)->fromSub($child, 'locked_users');
    $cte = DB::table('locked_users', $name)->with('locked_users', $child);
    $exists = DB::table('users', $name)->whereExists(static function (QueryBuilder $query): void {
        $query->from('users')->sharedLock();
    });
    $joined = DB::table('users', $name)->joinSub($child, 'locked_users', 'users.id', '=', 'locked_users.id');
    $union = DB::table('users', $name)->union($child);

    foreach ([$derived, $cte, $exists, $joined, $union] as $query) {
        if ($driver === 'sqlite') {
            expect(fn(): string => $compiler->compile($query->toPayload())->sql)->toThrow(LogicException::class);
        } else {
            expect($compiler->compile($query->toPayload())->lockingRead)->toBeTrue();
        }

        expect($compiler->compile(DB::table('users', $name)->toPayload())->lockingRead)->toBeFalse();
    }

    $predicate = DB::table('users', $name)->whereNested(static function (QueryBuilder $query): void {
        $query->where('id', '=', 1)->sharedLock();
    });
    expect(fn(): string => $compiler->compile($predicate->toPayload())->sql)->toThrow(LogicException::class, 'Nested WHERE predicates');
})->with('dblayer_drivers');

it('rejects deferred locking iterators after managed frame replacement', function (string $driver): void {
    $name = 'deferred_lock_frame_' . $driver;
    dblayerAddConnectionForDriver($driver, $name);
    $connection = DB::connection($name);
    $table = dblayerTable('deferred_lock');
    $connection->statement(sprintf('create table %s (id integer primary key)', $table));
    $connection->table($table)->insert(['id' => 1]);
    $query = $connection->table($table)->lockForUpdate();

    if ($driver === 'sqlite') {
        expect(fn(): Generator => $query->stream())->toThrow(LogicException::class)
            ->and(fn(): Generator => $query->unbufferedStream())->toThrow(LogicException::class);

        return;
    }

    $connection->begin();
    try {
        $stream = $query->stream();
        $unbuffered = $query->unbufferedStream(fetchSize: 1);
        $connection->commitTransaction();
        $connection->begin();
        $connection->table($table)->insert(['id' => 2]);

        expect(fn(): array => iterator_to_array($stream))->toThrow(ConnectionException::class, 'original writer or managed transaction frame')
            ->and(fn(): array => iterator_to_array($unbuffered))->toThrow(ConnectionException::class, 'original writer or managed transaction frame')
            ->and($connection->managedTransactionLevel())->toBe(1)
            ->and($connection->getPdo()->inTransaction())->toBeTrue()
            ->and($connection->table($table)->count())->toBe(2);
        $connection->rollbackTransaction();
        expect($connection->table($table)->count())->toBe(1);
    } finally {
        if ($connection->managedTransactionLevel() > 0) {
            $connection->rollbackTransaction();
        }
        dblayerDropTable($table, $name);
    }
})->with('dblayer_drivers');

it('rejects materialized locking reads when an executing observer replaces the managed frame', function (string $driver): void {
    $name = 'lock_observer_frame_' . $driver;
    dblayerAddConnectionForDriver($driver, $name);
    $connection = DB::connection($name);
    $table = dblayerTable('observer_lock');
    $connection->statement(sprintf('create table %s (id integer primary key)', $table));
    $connection->table($table)->insert(['id' => 1]);
    $query = $connection->table($table)->sharedLock();

    if ($driver === 'sqlite') {
        expect(fn(): array => $query->get())->toThrow(LogicException::class);

        return;
    }

    $connection->begin();
    $replaced = false;
    $listener = static function (QueryExecuting $event) use ($connection, $table, &$replaced): void {
        if ($event->connection === $connection && !$replaced && str_contains($event->sql, $table)) {
            $replaced = true;
            $connection->commitTransaction();
            $connection->begin();
            $connection->table($table)->insert(['id' => 2]);
        }
    };
    Events::listen('db.query.executing', $listener);

    try {
        expect(fn(): array => $query->get())->toThrow(QueryException::class, 'original writer or managed transaction frame')
            ->and($replaced)->toBeTrue()
            ->and($connection->getPdo()->inTransaction())->toBeTrue()
            ->and($connection->managedTransactionLevel())->toBe(1)
            ->and($connection->table($table)->count())->toBe(2);
        $connection->rollbackTransaction();
        expect($connection->table($table)->count())->toBe(1);
    } finally {
        Events::forget('db.query.executing', $listener);
        if ($connection->managedTransactionLevel() > 0) {
            $connection->rollbackTransaction();
        }
        dblayerDropTable($table, $name);
    }
})->with('dblayer_drivers');

it('releases a PostgreSQL cursor-owned transaction despite a failing declaration observer', function (): void {
    $name = 'pgsql_cursor_observer';
    dblayerAddConnectionForDriver('pgsql', $name);
    $connection = DB::connection($name);
    $table = dblayerTable('cursor_observer');
    $connection->statement(sprintf('create table %s (id integer primary key)', $table));
    $connection->table($table)->insert(['id' => 1]);

    $listener = static function (QueryExecuted $event) use ($connection, $table): void {
        if ($event->connection === $connection && str_contains($event->sql, $table)) {
            throw new RuntimeException('cursor observer failure');
        }
    };
    Events::listen('db.query.executed', $listener);

    try {
        $iterator = $connection->table($table)->lockForUpdate()->unbufferedStream(fetchSize: 1);
        expect(iterator_to_array($iterator))->toHaveCount(1)
            ->and(array_column(Events::getDiagnostics(), 'error'))->toContain('cursor observer failure')
            ->and($connection->getPdo()->inTransaction())->toBeFalse()
            ->and($connection->managedTransactionLevel())->toBe(0);
    } finally {
        Events::forget('db.query.executed', $listener);
        if ($connection->getPdo()->inTransaction()) {
            $connection->getPdo()->rollBack();
        }
        expect($connection->table($table)->count())->toBe(1);
        dblayerDropTable($table, $name);
    }
});

it('holds shared locks against independent writers until transaction completion', function (string $driver): void {
    $ownerName = 'shared_owner_' . $driver;
    $contenderName = 'shared_contender_' . $driver;
    dblayerAddConnectionForDriver($driver, $ownerName);
    dblayerAddConnectionForDriver($driver, $contenderName);
    $owner = DB::connection($ownerName);
    $contender = DB::connection($contenderName);
    $table = dblayerTable('shared_contention');
    $owner->statement(sprintf('create table %s (id integer primary key, value integer not null)', $table));
    $owner->table($table)->insert(['id' => 1, 'value' => 10]);

    try {
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $contender->statement('set innodb_lock_wait_timeout = 1');
        } elseif ($driver === 'mssql') {
            $contender->unprepared('set lock_timeout 250');
        } else {
            $contender->statement("set lock_timeout = '250ms'");
        }

        $owner->begin();
        expect($owner->table($table)->where('id', '=', 1)->sharedLock()->get())->toHaveCount(1);

        $contender->begin();
        expect($contender->table($table)->where('id', '=', 1)->sharedLock()->get())->toHaveCount(1);
        $contender->rollbackTransaction();

        expect(fn(): int => $contender->table($table)->where('id', '=', 1)->update(['value' => 20]))
            ->toThrow(QueryException::class)
            ->and($owner->managedTransactionLevel())->toBe(1)
            ->and($owner->getPdo()->inTransaction())->toBeTrue();

        $owner->commitTransaction();
        expect($contender->table($table)->where('id', '=', 1)->update(['value' => 20]))->toBe(1)
            ->and($contender->table($table)->where('id', '=', 1)->value('value'))->toBe(20);
    } finally {
        if ($contender->managedTransactionLevel() > 0) {
            $contender->rollbackTransaction();
        }
        if ($owner->managedTransactionLevel() > 0) {
            $owner->rollbackTransaction();
        }
        dblayerDropTable($table, $ownerName);
    }
})->with(['mysql', 'mariadb', 'pgsql', 'mssql']);

it('never replays a native locking read failure through a custom retry policy', function (string $driver): void {
    $name = 'locking_retry_' . $driver;
    dblayerAddConnectionForDriver($driver, $name);
    $connection = DB::connection($name);
    $table = dblayerTable('missing_lock_target');
    $query = $connection->table($table)->lockForUpdate();
    $attempts = 0;
    $policy = static function () use (&$attempts): bool {
        $attempts++;

        return true;
    };

    $connection->withQueryRetryPolicy($policy, static function () use ($query): void {
        expect(fn(): array => $query->get())->toThrow(QueryException::class)
            ->and(fn(): array => iterator_to_array($query->stream()))->toThrow(ConnectionException::class)
            ->and(fn(): array => iterator_to_array($query->unbufferedStream(fetchSize: 1)))->toThrow(ConnectionException::class);
    });

    expect($attempts)->toBe(0)
        ->and($connection->managedTransactionLevel())->toBe(0)
        ->and($connection->getPdo()->inTransaction())->toBeFalse();
})->with(['mysql', 'mariadb', 'pgsql', 'mssql']);
