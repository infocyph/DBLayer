<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\Connection\Pool;
use Infocyph\DBLayer\Connection\PoolManager;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Query\Executor;
use Infocyph\DBLayer\Query\QueryBuilder;
use Infocyph\DBLayer\Security\SecurityValidator;

/**
 * @param array<string,mixed> $overrides
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \InvalidArgumentException
 */
function dblayerBatchBConnection(array $overrides = []): Connection
{
    return new Connection(ConnectionConfig::fromArray(dblayerStringKeyedConfig(array_replace_recursive([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ], $overrides))), 'batch-b');
}

/**
 * @param array<string,mixed> $overrides
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \Infocyph\DBLayer\Exceptions\SecurityException
 * @throws \Throwable
 * @throws \Infocyph\DBLayer\Exceptions\QueryException
 */
function dblayerBatchBPopulatedConnection(array $overrides = []): Connection
{
    $connection = dblayerBatchBConnection($overrides);
    $connection->statement('create table items (id integer primary key, value text)');
    $connection->insert('insert into items (id, value) values (?, ?)', [1, 'one']);
    $connection->insert('insert into items (id, value) values (?, ?)', [2, 'two']);
    $connection->resetRuntimeStateForReuse();

    return $connection;
}

it('enforces cancellation and deadlines on warm cache hits and composes nested cancellation', function (): void {
    $connection = dblayerBatchBPopulatedConnection();
    $connection->setQueryCache(Cache::memory('dblayer-batch-b-cancellation'));
    $query = $connection->table('items')->orderBy('id')->cacheFor(60);

    expect($query->get())->toHaveCount(2);

    expect(fn(): mixed => $connection->withQueryCancellation(
        static fn(): bool => true,
        static fn(): array => $query->get(),
    ))->toThrow(ConnectionException::class);

    expect(fn(): mixed => $connection->withQueryDeadline(
        0.0,
        static fn(): array => $query->get(),
    ))->toThrow(ConnectionException::class);

    expect(fn(): mixed => $connection->withQueryCancellation(
        static fn(): bool => true,
        fn(): mixed => $connection->withQueryCancellation(
            static fn(): bool => false,
            fn(): mixed => $connection->scalar('select 1'),
        ),
    ))->toThrow(ConnectionException::class);
});

it('does not reuse a cached prepared statement while its streaming cursor is active', function (): void {
    $connection = dblayerBatchBPopulatedConnection([
        'statement_cache_enabled' => true,
        'statement_cache_size' => 8,
    ]);
    $sql = 'select id, value from items order by id';

    $stream = $connection->stream($sql);
    $stream->rewind();

    $row = $stream->current();
    \PHPUnit\Framework\Assert::assertIsArray($row);
    expect($row['id'] ?? null)->toBe(1)
        ->and($connection->select($sql))->toHaveCount(2);

    $stream->next();

    $row = $stream->current();
    \PHPUnit\Framework\Assert::assertIsArray($row);
    expect($stream->valid())->toBeTrue()
        ->and($row['id'] ?? null)->toBe(2);
});

it('rejects lazy results escaping PoolManager using scope and releases the lease', function (): void {
    $pool = new Pool([
        'min_connections' => 0,
        'max_connections' => 1,
    ]);
    $pool->addConfig('main', ConnectionConfig::fromArray([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ]));
    $manager = new PoolManager($pool);

    expect(fn() => $manager->using(
        'main',
        static fn(Connection $connection): Generator => $connection->stream('select 1 as value'),
    ))->toThrow(ConnectionException::class, 'Lazy results cannot escape');

    $lease = $manager->checkout('main');

    expect($lease->connection()->scalar('select 1'))->toBe(1);

    $lease->release();
});

it('discards a pooled wrapper released with a live stream and fences the stale iterator', function (): void {
    $pool = new Pool([
        'min_connections' => 0,
        'max_connections' => 1,
    ]);
    $pool->addConfig('main', ConnectionConfig::fromArray([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ]));
    $manager = new PoolManager($pool);
    $lease = $manager->checkout('main');
    $connection = $lease->connection();
    $connection->statement('create table items (id integer primary key, value text)');
    $connection->insert('insert into items (id, value) values (?, ?)', [1, 'one']);
    $connection->insert('insert into items (id, value) values (?, ?)', [2, 'two']);
    $stream = $connection->stream('select id, value from items order by id');
    $stream->rewind();

    $row = $stream->current();
    \PHPUnit\Framework\Assert::assertIsArray($row);
    expect($row['id'] ?? null)->toBe(1);

    $originalId = spl_object_id($connection);
    $lease->release();

    expect($pool->getStats()['idle_connections'])->toBe(0)
        ->and($pool->getStats()['total_connections'])->toBe(0);

    $next = $manager->checkout('main');

    expect(spl_object_id($next->connection()))->not->toBe($originalId)
        ->and($next->connection()->scalar('select 42'))->toBe(42);

    $stream->next();

    expect($stream->valid())->toBeFalse();

    $next->release();
});

it('restores native SQLite timeout state before pooled reuse', function (): void {
    $connection = dblayerBatchBConnection();
    $baseline = $connection->getPdo()->query('pragma busy_timeout');
    \PHPUnit\Framework\Assert::assertInstanceOf(PDOStatement::class, $baseline);
    $baselineValue = dblayerTestInt($baseline->fetchColumn());
    $baseline->closeCursor();
    $connection->setQueryTimeoutMs(123);

    $before = $connection->getPdo()->query('pragma busy_timeout');
    \PHPUnit\Framework\Assert::assertInstanceOf(PDOStatement::class, $before);
    $beforeValue = dblayerTestInt($before->fetchColumn());

    expect($beforeValue)->toBe(123)
        ->and($connection->resetRuntimeStateForReuse())->toBeTrue()
        ->and($connection->getQueryTimeoutMs())->toBeNull();

    $after = $connection->getPdo()->query('pragma busy_timeout');
    \PHPUnit\Framework\Assert::assertInstanceOf(PDOStatement::class, $after);
    expect(dblayerTestInt($after->fetchColumn()))->toBe($baselineValue);
});

it('escapes LIKE wildcard and escape characters exactly once', function (): void {
    $connection = dblayerBatchBConnection();
    $connection->statement('create table patterns (value text not null)');

    foreach (['a%b', 'a_b', 'a\\b'] as $value) {
        $connection->insert('insert into patterns (value) values (?)', [$value]);
    }

    foreach (['a%b', 'a_b', 'a\\b'] as $value) {
        $escaped = SecurityValidator::sanitizeLikePattern($value);
        $count = $connection->scalar(
            "select count(*) from patterns where value like ? escape '\\'",
            [$escaped],
        );

        expect(dblayerTestInt($count))->toBe(1);
    }

    expect(SecurityValidator::sanitizeLikePattern('a%b'))->toBe('a\\%b')
        ->and(SecurityValidator::sanitizeLikePattern('a_b'))->toBe('a\\_b')
        ->and(SecurityValidator::sanitizeLikePattern('a\\b'))->toBe('a\\\\b');
});

it('drops only DBLayer-owned private result caches during runtime reset', function (): void {
    $connection = dblayerBatchBPopulatedConnection();
    $private = $connection->queryCache();

    expect($connection->resetRuntimeStateForReuse())->toBeTrue()
        ->and($connection->queryCache())->not->toBe($private);

    $shared = Cache::memory('dblayer-batch-b-shared');
    $connection->setQueryCache($shared);

    expect($connection->resetRuntimeStateForReuse())->toBeTrue()
        ->and($connection->queryCache())->toBe($shared);
});

it('rejects bypassing a manager checkout through the low-level pool and duplicate idle release', function (): void {
    $pool = new Pool(['min_connections' => 0, 'max_connections' => 1]);
    $pool->addConfig('main', ConnectionConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:']));
    $manager = new PoolManager($pool);
    $other = new PoolManager($pool);
    $lease = $manager->checkout('main');
    $connection = $lease->connection();

    expect(fn() => $pool->releaseConnection('main', $connection))->toThrow(ConnectionException::class, 'another checkout API')
        ->and(fn() => $other->release($connection))->toThrow(ConnectionException::class)
        ->and(fn() => $other->checkout('main'))->toThrow(ConnectionException::class)
        ->and($pool->getStats()['active_connections'])->toBe(1);
    $lease->release();

    expect(fn() => $pool->releaseConnection('main', $connection))->toThrow(ConnectionException::class, 'foreign connection');
    $legacy = $manager->get('main');
    expect($legacy)->not->toBe($connection)
        ->and(fn() => $pool->releaseConnection('main', $legacy))->toThrow(ConnectionException::class, 'another checkout API');
    $manager->release($legacy);
    expect(fn() => $pool->releaseConnection('main', $legacy))->toThrow(ConnectionException::class, 'already idle');

    $direct = $pool->getConnection('main');
    expect($direct)->toBe($legacy);
    $pool->releaseConnection('main', $direct);
    expect($pool->getStats()['idle_connections'])->toBe(1);
});

it('invalidates a failed lease release and retains the primary scoped callback error', function (): void {
    $pool = new Pool(['min_connections' => 0, 'max_connections' => 1]);
    $pool->addConfig('main', ConnectionConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:']));
    $manager = new PoolManager($pool);
    $lease = $manager->checkout('main');
    $pool->closeAll();

    expect(fn() => $lease->release())->toThrow(ConnectionException::class, 'foreign connection')
        ->and($lease->isReleased())->toBeTrue()
        ->and(fn() => $lease->connection())->toThrow(ConnectionException::class);

    expect(fn() => $manager->using('main', static function () use ($pool): never {
        $pool->closeAll();

        throw new LogicException('primary callback failure');
    }))->toThrow(LogicException::class, 'primary callback failure');

    $next = $manager->checkout('main');
    expect($next->connection()->scalar('select 42'))->toBe(42);
    $next->release();
});

it('reserves an idle connection during an interleaved health probe', function (bool $drain): void {
    $pool = new Pool(['min_connections' => 0, 'max_connections' => 1]);
    $pool->addConfig('main', ConnectionConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:']));
    $manager = new PoolManager($pool);
    $connection = $manager->get('main');
    $manager->release($connection);

    $pdo = new class('sqlite::memory:') extends PDO {
        /** @throws LogicException */
        #[\Override]
        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
        {
            if ($fetchMode !== null || $fetchModeArgs !== [] || Fiber::suspend('health-probe') !== 'resume-probe') {
                throw new LogicException('Unexpected health probe arguments or resume value.');
            }

            return parent::query($query);
        }
    };
    (new ReflectionProperty($connection, 'pdo'))->setValue($connection, $pdo);

    $probe = new Fiber(static function () use ($pool): void {
        $pool->healthCheck();
    });
    expect($probe->start())->toBe('health-probe')
        ->and($probe->isSuspended())->toBeTrue()
        ->and(fn() => $manager->checkout('main'))->toThrow(ConnectionException::class);
    if ($drain) {
        $pool->drain('main');
    }
    $probe->resume('resume-probe');
    expect($probe->isTerminated())->toBeTrue()
        ->and($pool->getStats()['idle_connections'])->toBe($drain ? 0 : 1);
    if ($drain) {
        expect(fn() => $manager->checkout('main'))->toThrow(ConnectionException::class, 'draining');

        return;
    }

    $next = $manager->checkout('main');
    expect($next->connection())->toBe($connection);
    $connection->disconnect();
    $next->release();
})->with([false, true]);

it('keeps nontransactional reads free of transaction manager allocation', function (): void {
    $connection = dblayerBatchBConnection(['statement_cache_enabled' => true]);
    $manager = new ReflectionProperty($connection, 'transactionManager');

    expect($connection->transactionLevel())->toBe(0)
        ->and($connection->transactionStats())->toBe([])
        ->and($connection->scalar('select 1'))->toBe(1)
        ->and($connection->scalar('select 1'))->toBe(1)
        ->and($manager->getValue($connection))->toBeNull();

    expect($connection->transaction(static fn(Connection $active): Connection => $active))->toBe($connection)
        ->and($connection->transactionLevel())->toBe(0)
        ->and($connection->transactionStats()['committed'] ?? null)->toBe(1);
});


it('preserves structured native failure metadata through connection and builder wrappers', function (): void {
    $connection = dblayerBatchBPopulatedConnection();

    try {
        $connection->insert('insert into items (id, value) values (?, ?)', [1, 'duplicate']);
        throw new \LogicException('Expected a native unique constraint failure.');
    } catch (ConnectionException $failure) {
        expect($failure->nativeSqlState())->toBe('23000')
            ->and($failure->nativeDriverCode())->toBeIn([19, 1555]);
    }

    try {
        $connection->table('items')->insert(['id' => 1, 'value' => 'duplicate']);
        throw new \LogicException('Expected a native unique constraint failure.');
    } catch (\Infocyph\DBLayer\Exceptions\QueryException $failure) {
        expect($failure->nativeSqlState())->toBe('23000')
            ->and($failure->nativeDriverCode())->toBeIn([19, 1555]);
    }

    $unrelated = \Infocyph\DBLayer\Exceptions\QueryException::invalidParameter('id', 'Invalid value.');
    expect($unrelated->nativeSqlState())->toBeNull()
        ->and($unrelated->nativeDriverCode())->toBeNull()
        ->and($connection->table('items')->count())->toBe(2);
});


it('classifies only proven native constraint kinds and preserves ambiguous errors', function (
    string $driver,
    string $state,
    int $code,
    ?string $kind,
): void {
    $native = new PDOException('Diagnostic text is not the classifier.');
    $native->errorInfo = [$state, $code, 'untrusted diagnostic'];
    $failure = ConnectionException::queryFailed('insert into items (id) values (?)', 'native failure', $native);
    $wrapped = \Infocyph\DBLayer\Exceptions\QueryException::executionFailed('insert into items (id) values (?)', 'wrapped failure', failure: $failure);

    expect($wrapped->nativeSqlState())->toBe($state)
        ->and($wrapped->nativeDriverCode())->toBe($code)
        ->and($wrapped->nativeConstraintKind($driver))->toBe($kind)
        ->and($wrapped->isNativeUniqueViolation($driver))->toBe($kind === 'unique')
        ->and($wrapped->getMessage())->not->toContain('untrusted diagnostic');
})->with([
    ['pgsql', '23505', 7, 'unique'],
    ['pgsql', '23503', 7, 'foreign_key'],
    ['pgsql', '23514', 7, 'check'],
    ['pgsql', '23502', 7, 'not_null'],
    ['mysql', '23000', 1062, 'unique'],
    ['mysql', '23000', 1452, 'foreign_key'],
    ['mysql', 'HY000', 3819, 'check'],
    ['mysql', '23000', 1048, 'not_null'],
    ['mariadb', '23000', 1062, 'unique'],
    ['mariadb', '23000', 4025, 'check'],
    ['mariadb', '22001', 1406, null],
    ['sqlite', '23000', 1555, 'unique'],
    ['sqlite', 'HY000', 1555, 'unique'],
    ['sqlite', 'HY000', 2067, 'unique'],
    ['sqlite', 'HY000', 19, null],
    ['sqlite', 'HY000', 787, 'foreign_key'],
    ['sqlite', 'HY000', 275, 'check'],
    ['sqlite', 'HY000', 1299, 'not_null'],
    ['sqlite', '22000', 1555, null],
    ['mssql', '23000', 2601, 'unique'],
    ['mssql', '23000', 2627, 'unique'],
    ['mssql', '23000', 547, 'foreign_key_or_check'],
    ['mssql', '23000', 515, 'not_null'],
    ['unknown', '23000', 1062, null],
]);

it('preserves native operational classifications across transaction wrapping', function (
    string $driver,
    string $state,
    int $code,
    ?string $kind,
): void {
    $native = new PDOException('Unexpected diagnostic text.');
    $native->errorInfo = [$state, $code, 'deadlock timeout'];
    $failure = ConnectionException::queryFailed('select 1', 'native failure', $native);
    $wrapped = \Infocyph\DBLayer\Exceptions\TransactionException::failed($failure);

    expect($wrapped->nativeFailureKind($driver))->toBe($kind);
})->with([
    ['pgsql', '40P01', 7, 'deadlock'],
    ['pgsql', '40001', 7, 'serialization_failure'],
    ['pgsql', '57014', 7, 'cancelled_or_timeout'],
    ['pgsql', '55P03', 7, 'lock_unavailable'],
    ['pgsql', '57P01', 7, 'connection_failure'],
    ['pgsql', '40003', 7, 'unknown_completion'],
    ['mysql', 'HY000', 2013, 'connection_failure'],
    ['mysql', '40001', 1213, 'deadlock'],
    ['mariadb', 'HY000', 1205, 'lock_timeout'],
    ['mssql', '40001', 1205, 'deadlock'],
    ['mssql', '42000', 1222, 'lock_timeout'],
    ['mssql', 'HYT00', 0, 'timeout'],
    ['mssql', 'HY008', 0, 'cancelled'],
    ['mssql', '08007', 0, 'unknown_completion'],
    ['mssql', '08S01', 0, 'connection_failure'],
    ['sqlite', 'HY000', 1205, null],
    ['mysql', '23000', 1062, null],
]);

it('does not replay atomic claims through an opt-in query retry policy', function (): void {
    $connection = dblayerBatchBPopulatedConnection();
    $policyCalls = 0;
    $policy = static function () use (&$policyCalls): bool {
        $policyCalls++;

        return true;
    };

    expect(fn(): mixed => $connection->withQueryRetryPolicy($policy, static fn(): bool => $connection->table('items')->insertIfAbsent(['id' => 3, 'value' => 'three'], ['value'])))
        ->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
    expect($policyCalls)->toBe(0)
        ->and($connection->table('items')->count())->toBe(2);
});

it('rejects simulated atomic claim outcomes', function (): void {
    $connection = dblayerBatchBPopulatedConnection();

    expect(fn(): array => $connection->pretend(static function (Connection $active): void {
        $active->table('items')->insertIfAbsent(['id' => 3, 'value' => 'three'], ['id']);
    }))
        ->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
    expect($connection->table('items')->count())->toBe(2);
});

it('keeps sensitive native diagnostics out of atomic claim exceptions', function (): void {
    $connection = dblayerBatchBConnection();
    $connection->statement('create table items (id integer primary key, value text constraint "private-claim-diagnostic" check (value <> \'three\'))');
    $connection->table('items')->insert(['id' => 1, 'value' => 'one']);
    $connection->table('items')->insert(['id' => 2, 'value' => 'two']);

    try {
        $connection->table('items')->insertIfAbsent(['id' => 3, 'value' => 'three'], ['id']);
        throw new LogicException('Expected native claim failure.');
    } catch (\Infocyph\DBLayer\Exceptions\QueryException $failure) {
        expect($failure->getMessage())->not->toContain('private-claim-diagnostic')
            ->and($failure->nativeSqlState())->toBe('23000')
            ->and($failure->nativeDriverCode())->not->toBeNull();
    }
    expect($connection->table('items')->count())->toBe(2);
});

it('rejects SQL expressions in structured upsert conflict and update identifiers', function (string $target, string $update): void {
    $connection = dblayerBatchBPopulatedConnection();
    $query = $connection->table('items');

    expect(fn(): \Infocyph\DBLayer\Query\Core\QueryPayload => $query->toInsertPayload([['id' => 1, 'value' => 'changed']], mode: 'upsert', uniqueBy: [$target], upsertUpdate: [$update]))
        ->toThrow(LogicException::class, 'plain qualified identifier');
    expect($connection->table('items')->count())->toBe(2);
})->with([
    ['id DESC', 'value'],
    ['id', 'value = NULL'],
    ['id', 'value(foo)'],
]);

it('overrides unrelated SQLite schema conflict policies only for atomic claims', function (): void {
    $connection = dblayerBatchBConnection();
    $connection->statement('create table claim_policy (id integer primary key, external_id integer unique on conflict ignore, value text not null on conflict replace default \'fallback\')');
    $query = $connection->table('claim_policy');
    expect($query->insertIfAbsent(['id' => 1, 'external_id' => 10, 'value' => 'original'], ['id']))->toBeTrue()
        ->and($query->insertIfAbsent(['id' => 1, 'external_id' => 11, 'value' => 'changed'], ['id']))->toBeFalse();
    expect(fn(): bool => $query->insertIfAbsent(['id' => 2, 'external_id' => 10, 'value' => 'unrelated'], ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
    expect(fn(): bool => $query->insertIfAbsent(['id' => 2, 'external_id' => 12, 'value' => null], ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
    expect($query->count())->toBe(1)->and($query->value('value'))->toBe('original');
});

it('keeps the 6.3 atomic claim override and named arguments compatible', function (): void {
    $connection = dblayerBatchBPopulatedConnection();
    $builder = new class($connection, new Executor($connection)) extends QueryBuilder {
        /**
         * @param array<array-key,mixed> $values
         * @param array<array-key,mixed> $uniqueBy
         * @throws \Throwable
         */
        #[\Override]
        public function insertIfAbsent(array $values, array $uniqueBy): bool
        {
            return parent::insertIfAbsent($values, $uniqueBy);
        }
    };
    $builder->from('items');

    expect($builder->insertIfAbsent(values: ['id' => 3, 'value' => 'three'], uniqueBy: ['id']))->toBeTrue()
        ->and($builder->insertIfAbsent(values: ['id' => 3, 'value' => 'changed'], uniqueBy: ['id']))->toBeFalse()
        ->and($builder->count())->toBe(3);
});

it('uses native partial index predicates and NULL uniqueness for targetless claims', function (): void {
    $connection = dblayerBatchBConnection();
    $connection->statement('create table claims (business_key text, active integer not null)');
    $connection->statement('create unique index claims_active on claims (business_key) where active = 1');
    $query = $connection->table('claims');

    expect($query->insertIfAbsentAny(['business_key' => 'same', 'active' => 0]))->toBeTrue()
        ->and($query->insertIfAbsentAny(['business_key' => 'same', 'active' => 0]))->toBeTrue()
        ->and($query->insertIfAbsentAny(['business_key' => 'same', 'active' => 1]))->toBeTrue()
        ->and($query->insertIfAbsentAny(['business_key' => 'same', 'active' => 1]))->toBeFalse()
        ->and($query->insertIfAbsentAny(['business_key' => null, 'active' => 1]))->toBeTrue()
        ->and($query->insertIfAbsentAny(['business_key' => null, 'active' => 1]))->toBeTrue()
        ->and($query->count())->toBe(5);
});

it('normalizes SQLite count_changes claim outcomes independently of fetch mode', function (): void {
    $connection = dblayerBatchBPopulatedConnection();
    $connection->getPdo()->exec('pragma count_changes = on');
    $connection->setFetchMode(PDO::FETCH_COLUMN);

    expect($connection->table('items')->insertIfAbsent(['id' => 3, 'value' => 'three'], ['id']))->toBeTrue()
        ->and($connection->table('items')->insertIfAbsent(['id' => 3, 'value' => 'changed'], ['id']))->toBeFalse();
    $connection->setFetchMode(PDO::FETCH_ASSOC);
    expect($connection->table('items')->count())->toBe(3)
        ->and($connection->table('items')->where('id', '=', 3)->value('value'))->toBe('three');
});

it('invalidates a successful atomic claim before executed observers can read cached rows', function (): void {
    $connection = dblayerBatchBPopulatedConnection();
    $connection->setQueryCache(Cache::memory('dblayer-claim-observer'));
    $read = $connection->table('items')->orderBy('id')->cacheFor(60);
    expect($read->get())->toHaveCount(2);
    $seen = null;
    $listener = static function (\Infocyph\DBLayer\Events\DatabaseEvents\QueryExecuted $event) use ($read, &$seen): void {
        if ($event->rowsAffected === 1) {
            $seen = count($read->get());
        }
    };
    \Infocyph\DBLayer\Events\Events::listen('db.query.executed', $listener);
    try {
        expect($connection->table('items')->insertIfAbsent(['id' => 3, 'value' => 'three'], ['id']))->toBeTrue()
            ->and($seen)->toBe(3);
    } finally {
        \Infocyph\DBLayer\Events\Events::forget('db.query.executed', $listener);
    }
});

it('retains non-replayable semantics in directly executed compiled claims', function (): void {
    $connection = dblayerBatchBPopulatedConnection();
    $compiled = $connection->getCompiler()->compile($connection->table('items')->toInsertPayload(
        [['id' => 3, 'value' => 'three']], mode: 'claim', uniqueBy: ['value'],
    ));
    expect($compiled->claimTable)->toBe('items');
    $policyCalls = 0;
    $policy = static function () use (&$policyCalls): bool {
        $policyCalls++;

        return true;
    };
    expect(fn(): mixed => $connection->withQueryRetryPolicy($policy, static fn(): \Infocyph\DBLayer\Query\Core\DriverResult => $connection->runCompiled($compiled)))
        ->toThrow(ConnectionException::class);
    expect($policyCalls)->toBe(0)->and($connection->table('items')->count())->toBe(2);
});

it('invalidates the compiled atomic claim table without a separate builder cache callback', function (): void {
    $connection = dblayerBatchBPopulatedConnection();
    $connection->setQueryCache(Cache::memory('compiled-claim-cache'));
    $read = $connection->table('items')->orderBy('id')->cacheFor(60);
    expect($read->get())->toHaveCount(2);
    $compiled = $connection->getCompiler()->compile($connection->table('items')->toInsertPayload(
        [['id' => 3, 'value' => 'three']], mode: 'claim', uniqueBy: ['id'],
    ));
    expect($connection->runCompiled($compiled)->rowCount)->toBe(1)
        ->and($read->get())->toHaveCount(3);
});

it('rejects SQLite suppressing and rewriting triggers before claim execution', function (): void {
    $connection = dblayerBatchBPopulatedConnection();
    $connection->statement('create trigger suppress_claim before insert on items begin select raise(ignore); end');
    expect(fn(): bool => $connection->table('items')->insertIfAbsent(['id' => 3, 'value' => 'three'], ['id']))
        ->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class, 'eligible ordinary table');
    $connection->statement('drop trigger suppress_claim');
    $connection->statement('create temp trigger rewrite_claim after insert on main.items begin update items set id = id + 10 where id = new.id; end');
    expect(fn(): bool => $connection->table('main.items')->insertIfAbsent(['id' => 3, 'value' => 'three'], ['id']))
        ->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class, 'eligible ordinary table');
    expect($connection->table('items')->count())->toBe(2);
    $connection->statement('drop trigger rewrite_claim');
    expect($connection->table('items')->insertIfAbsent(['id' => 3, 'value' => 'three'], ['id']))->toBeTrue();
});

it('refuses atomic claims on PDO handles that can silently report native failures', function (): void {
    $connection = dblayerBatchBPopulatedConnection();
    $pdo = $connection->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
    try {
        expect(fn(): bool => $connection->table('items')->insertIfAbsent(['id' => 3, 'value' => 'three'], ['id']))
            ->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class, 'PDO exception error mode');
    } finally {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    expect($connection->table('items')->count())->toBe(2)
        ->and($connection->table('items')->insertIfAbsent(['id' => 3, 'value' => 'three'], ['id']))->toBeTrue();
});

it('rejects SQLite claims when declared native integrity constraints are disabled', function (): void {
    $connection = dblayerBatchBConnection();
    $pdo = $connection->getPdo();
    $pdo->exec('pragma foreign_keys = off');
    $connection->statement('create table claim_parents (id integer primary key)');
    $connection->statement('create table claim_children (id integer primary key, parent_id integer references claim_parents(id), value integer check (value > 0))');
    $connection->table('claim_parents')->insert(['id' => 1]);
    $query = $connection->table('claim_children');
    expect(fn(): bool => $query->insertIfAbsent(['id' => 1, 'parent_id' => 2, 'value' => 1], ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
    $pdo->exec('pragma foreign_keys = on');
    expect(fn(): bool => $query->insertIfAbsent(['id' => 1, 'parent_id' => 2, 'value' => 1], ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
    $pdo->exec('pragma ignore_check_constraints = on');
    expect(fn(): bool => $query->insertIfAbsent(['id' => 1, 'parent_id' => 1, 'value' => 0], ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
    $pdo->exec('pragma ignore_check_constraints = off');
    expect(fn(): bool => $query->insertIfAbsent(['id' => 1, 'parent_id' => 1, 'value' => 0], ['id']))->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
    expect($query->count())->toBe(0)
        ->and($query->insertIfAbsent(['id' => 1, 'parent_id' => 1, 'value' => 1], ['id']))->toBeTrue()
        ->and($query->insertIfAbsent(['id' => 1, 'parent_id' => 1, 'value' => 1], ['id']))->toBeFalse();
});

it('rejects impossible native claim affected counts before exposing an outcome', function (int $affected): void {
    $connection = dblayerBatchBConnection();
    $validate = new ReflectionMethod($connection, 'validateClaimAffectedRows');
    expect(fn(): mixed => $validate->invoke($connection, $affected))
        ->toThrow(ConnectionException::class, 'Unexpected native affected row count');
})->with([-1, 2]);

it('rejects a successful native multirow result in the single-row claim normalization path', function (): void {
    $connection = dblayerBatchBPopulatedConnection();
    $statement = $connection->getPdo()->prepare('insert into items (id, value) values (?, ?), (?, ?)');
    \PHPUnit\Framework\Assert::assertInstanceOf(PDOStatement::class, $statement);
    $statement->execute([3, 'three', 4, 'four']);
    $normalize = new ReflectionMethod($connection, 'nativeClaimAffectedRows');
    expect(fn(): mixed => $normalize->invoke($connection, $statement))
        ->toThrow(ConnectionException::class, 'Unexpected native affected row count');
});
