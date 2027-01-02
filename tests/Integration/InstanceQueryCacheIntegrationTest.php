<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\CacheLayer\Cache\CacheInterface;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\Events\DatabaseEvents\QueryExecuted;
use Infocyph\DBLayer\Events\DatabaseEvents\QueryExecuting;
use Infocyph\DBLayer\Events\Events;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Query\QueryBuilder;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \InvalidArgumentException
 */
function dblayerInstanceCachedSqliteConnection(): Connection
{
    return new Connection(
        ConnectionConfig::fromArray([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]),
        'instance-cache',
    );
}

/**
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \InvalidArgumentException
 * @throws \Throwable
 */
function dblayerSeededQueryCacheConnection(): Connection
{
    $connection = dblayerInstanceCachedSqliteConnection();
    $connection->statement('create table cache_items (id integer primary key)');
    $connection->table('cache_items')->insert(['id' => 1]);

    return $connection;
}

/**
 * @throws \Throwable
 */
function dblayerClaimCacheItem(QueryBuilder $query, int $id, bool $anyUnique): bool
{
    $values = ['id' => $id];

    return $anyUnique ? $query->insertIfAbsentAny($values) : $query->insertIfAbsent($values, ['id']);
}

it('invalidates qualified and joined PostgreSQL dependencies across default schemas', function (): void {
    $config = dblayerRequireDriver('pgsql');
    $schemaA = dblayerTable('cache_schema_a');
    $schemaB = dblayerTable('cache_schema_b');
    $first = new Connection(ConnectionConfig::fromArray($config + ['schema' => $schemaA]), 'schema-cache');
    $second = new Connection(ConnectionConfig::fromArray($config + ['schema' => $schemaB]), 'schema-cache');
    $setup = new Connection(ConnectionConfig::fromArray($config), 'schema-cache-setup');
    $cache = Cache::memory('schema-cache-' . bin2hex(random_bytes(4)));
    $first->setQueryCache($cache);
    $second->setQueryCache($cache);

    try {
        $setup->statement("create schema {$schemaA}");
        $setup->statement("create schema {$schemaB}");
        $setup->statement("create table {$schemaA}.items (id integer primary key, value text)");
        $setup->statement("create table {$schemaB}.items (id integer primary key, value text)");
        $setup->statement("create table {$schemaB}.labels (item_id integer primary key, label text)");
        $first->table('items')->insert(['id' => 1, 'value' => 'original']);
        $second->table('items')->insert(['id' => 1, 'value' => 'isolated']);
        $second->table('labels')->insert(['item_id' => 1, 'label' => 'before']);

        $read = fn(): ?array => $second->table("{$schemaA}.items")->cacheFor(60)->first();
        $join = fn(): array => $first->table('items')
            ->join("{$schemaB}.labels", 'items.id', '=', "{$schemaB}.labels.item_id")
            ->select('items.value', "{$schemaB}.labels.label")->cacheFor(60)->get();

        expect($read()['value'] ?? null)->toBe('original')
            ->and($join()[0]['label'])->toBe('before');
        $first->table('items')->where('id', '=', 1)->update(['value' => 'changed']);
        $second->table('labels')->where('item_id', '=', 1)->update(['label' => 'after']);

        expect($read()['value'] ?? null)->toBe('changed')
            ->and($join()[0]['label'])->toBe('after')
            ->and($second->table('items')->cacheFor(60)->first()['value'] ?? null)->toBe('isolated');
        $second->table("{$schemaA}.items")->where('id', '=', 1)->update(['value' => 'qualified-write']);
        expect($first->table('items')->cacheFor(60)->first()['value'] ?? null)->toBe('qualified-write');
    } finally {
        $first->disconnect();
        $second->disconnect();
        $setup->statement("drop schema if exists {$schemaA} cascade");
        $setup->statement("drop schema if exists {$schemaB} cascade");
        $setup->disconnect();
    }
});

it('uses an explicitly connection-owned cache without static DB registration', function (): void {
    $connection = dblayerInstanceCachedSqliteConnection();
    $cache = Cache::memory('instance-query-cache-' . bin2hex(random_bytes(4)));
    $connection->setQueryCache($cache);

    expect($connection->queryCache())->toBe($cache);

    $connection->statement('create table cache_items (id integer primary key, value text not null)');
    $connection->table('cache_items')->insert(['id' => 1, 'value' => 'first']);

    $read = static fn(): array => $connection->table('cache_items')
        ->where('id', '=', 1)
        ->cacheFor(60)
        ->first() ?? [];

    expect($read()['value'] ?? null)->toBe('first');

    $connection->table('cache_items')
        ->where('id', '=', 1)
        ->update(['value' => 'second']);

    expect($read()['value'] ?? null)->toBe('second');
});

it('keys cached raw queries by the exact compiled SQL', function (): void {
    $connection = dblayerSeededQueryCacheConnection();
    $first = $connection->table('cache_items')->whereRaw('id = 1')->cacheFor(60)->cacheTags('items');
    $second = $connection->table('cache_items')->whereRaw('id  =  1')->cacheFor(60)->cacheTags('items');
    $before = $connection->getStats()['reads'];

    expect($first->get())->toBe([['id' => 1]])
        ->and($second->get())->toBe([['id' => 1]])
        ->and($connection->getStats()['reads'])->toBe($before + 2);
    $first->get();
    $second->get();
    expect($connection->getStats()['reads'])->toBe($before + 2);
});

it('invalidates SQLite cache dependencies across qualified and unqualified names', function (?string $namespace): void {
    $connection = dblayerInstanceCachedSqliteConnection();
    $connection->setQueryCache(Cache::memory('cache-qualified-sqlite-' . bin2hex(random_bytes(4))));
    if ($namespace === 'aux') {
        $connection->statement("ATTACH DATABASE ':memory:' AS aux");
    }
    $qualified = ($namespace ?? 'main') . '.cache_items';
    $connection->statement('CREATE TABLE ' . $qualified . ' (id INTEGER PRIMARY KEY, qty INTEGER)');
    $connection->table($qualified)->insert(['id' => 1, 'qty' => 1]);
    $read = $connection->table('cache_items')->cacheFor(60);
    expect($read->get())->toBe([['id' => 1, 'qty' => 1]]);

    $connection->table($qualified)->where('id', '=', 1)->update(['qty' => 2]);
    expect($read->get())->toBe([['id' => 1, 'qty' => 2]]);

    $qualifiedRead = $connection->table($qualified)->cacheFor(60);
    expect($qualifiedRead->get())->toBe([['id' => 1, 'qty' => 2]]);
    $connection->table('cache_items')->where('id', '=', 1)->update(['qty' => 3]);
    expect($qualifiedRead->get())->toBe([['id' => 1, 'qty' => 3]]);
})->with([[null], ['aux']]);

it('records cached reads in pretend mode without populating or evicting cache entries', function (): void {
    $connection = dblayerSeededQueryCacheConnection();
    $read = $connection->table('cache_items')->cacheFor(60);
    $expected = [['id' => 1]];

    expect($connection->pretend(static function () use ($read): void {
        expect($read->get())->toBe([]);
    }))->toHaveCount(1)->and($read->get())->toBe($expected);

    $before = $connection->getStats()['reads'];
    expect($connection->pretend(static function (Connection $connection) use ($read): void {
        $connection->invalidateQueryCacheTagsAfterCommit([$connection->cacheTableTag('cache_items')]);
        expect($read->get())->toBe([]);
    }))->toHaveCount(1)->and($read->get())->toBe($expected)
        ->and($connection->getStats()['reads'])->toBe($before);
});

it('bypasses cached associative results when the requested fetch mode is numeric', function (): void {
    $connection = dblayerSeededQueryCacheConnection();
    $read = $connection->table('cache_items')->cacheFor(60);
    expect($read->get())->toBe([['id' => 1]]);

    $connection->setFetchMode(PDO::FETCH_NUM);
    expect($read->get())->toBe([[1]]);

    $connection->setFetchMode(PDO::FETCH_ASSOC);
    expect($read->get())->toBe([['id' => 1]]);
});

it('keeps rows fetched in an observer-selected mode out of the associative cache', function (): void {
    $connection = dblayerSeededQueryCacheConnection();
    $read = $connection->table('cache_items')->cacheFor(60);
    $listener = static function (QueryExecuted $event) use ($connection): void {
        if ($event->connection === $connection) {
            $connection->setFetchMode(PDO::FETCH_NUM);
        }
    };

    Events::listen('db.query.executed', $listener);
    try {
        expect($read->get())->toBe([[1]]);
    } finally {
        Events::forget('db.query.executed', $listener);
        $connection->setFetchMode(PDO::FETCH_ASSOC);
    }

    expect($read->get())->toBe([['id' => 1]]);
});

it('invalidates cached rows when an earlier schema statement survives a later failure', function (): void {
    $connection = dblayerSeededQueryCacheConnection();
    $connection->setQueryCache(Cache::memory('partial-ddl-' . bin2hex(random_bytes(4))));
    $schema = new SchemaManager($connection);
    $read = static fn(): array => $connection->table('cache_items')->cacheFor(60)->get();

    expect($read())->toBe([['id' => 1]]);
    expect(fn() => $schema->table('cache_items', static function (Blueprint $table): void {
        $table->string('label')->nullable();
        $table->integer('id');
    }))->toThrow(ConnectionException::class);
    expect($schema->hasColumn('cache_items', 'label'))->toBeTrue()
        ->and($read())->toBe([['id' => 1, 'label' => null]]);
});

it('invalidates only after a successful top-level commit', function (): void {
    $connection = dblayerInstanceCachedSqliteConnection();
    $connection->setQueryCache(Cache::memory('instance-query-cache-tx-' . bin2hex(random_bytes(4))));
    $connection->statement('create table cache_items (id integer primary key, value text not null)');
    $connection->table('cache_items')->insert(['id' => 1, 'value' => 'stable']);

    $read = static fn(): array => $connection->table('cache_items')
        ->where('id', '=', 1)
        ->cacheFor(60)
        ->first() ?? [];

    expect($read()['value'] ?? null)->toBe('stable');

    $connection->beginTransaction();
    $connection->table('cache_items')->where('id', '=', 1)->update(['value' => 'rolled-back']);
    $connection->rollbackTransaction();

    expect($read()['value'] ?? null)->toBe('stable');

    $connection->beginTransaction();
    $connection->table('cache_items')->where('id', '=', 1)->update(['value' => 'committed']);
    $connection->commitTransaction();

    expect($read()['value'] ?? null)->toBe('committed');
});

it('keeps invalidation bound to the exact connection instance', function (): void {
    $database = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR
        . 'dblayer-instance-cache-'
        . bin2hex(random_bytes(8))
        . '.sqlite';
    $first = null;
    $second = null;

    try {
        $config = ConnectionConfig::fromArray([
            'driver' => 'sqlite',
            'database' => $database,
        ]);
        $first = new Connection($config, 'same-name');
        $second = new Connection($config, 'same-name');
        $first->setQueryCache(Cache::memory('instance-cache-first-' . bin2hex(random_bytes(4))));
        $second->setQueryCache(Cache::memory('instance-cache-second-' . bin2hex(random_bytes(4))));

        $first->statement('create table cache_items (id integer primary key, value text not null)');
        $first->table('cache_items')->insert(['id' => 1, 'value' => 'before']);

        $firstRead = static fn(): array => $first->table('cache_items')->where('id', '=', 1)->cacheFor(60)->first() ?? [];
        $secondRead = static fn(): array => $second->table('cache_items')->where('id', '=', 1)->cacheFor(60)->first() ?? [];

        expect($firstRead()['value'] ?? null)->toBe('before')
            ->and($secondRead()['value'] ?? null)->toBe('before');

        $first->table('cache_items')->where('id', '=', 1)->update(['value' => 'after']);

        expect($firstRead()['value'] ?? null)->toBe('after')
            ->and($secondRead()['value'] ?? null)->toBe('before');
    } finally {
        $first?->disconnect();
        $second?->disconnect();

        if (is_file($database)) {
            unlink($database);
        }
    }
});

it('coordinates invalidation across instances that deliberately share one cache backend', function (): void {
    $database = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR
        . 'dblayer-shared-instance-cache-'
        . bin2hex(random_bytes(8))
        . '.sqlite';
    $first = null;
    $second = null;

    try {
        $config = ConnectionConfig::fromArray([
            'driver' => 'sqlite',
            'database' => $database,
        ]);
        $sharedCache = Cache::memory('instance-cache-shared-' . bin2hex(random_bytes(4)));
        $first = new Connection($config, 'shared-name');
        $second = new Connection($config, 'shared-name');
        $first->setQueryCache($sharedCache);
        $second->setQueryCache($sharedCache);

        $first->statement('create table cache_items (id integer primary key, value text not null)');
        $first->table('cache_items')->insert(['id' => 1, 'value' => 'before']);

        $secondRead = static fn(): array => $second->table('cache_items')
            ->where('id', '=', 1)
            ->cacheFor(60)
            ->first() ?? [];

        expect($secondRead()['value'] ?? null)->toBe('before');

        $first->table('cache_items')->where('id', '=', 1)->update(['value' => 'after']);

        expect($secondRead()['value'] ?? null)->toBe('after');
    } finally {
        $first?->disconnect();
        $second?->disconnect();

        if (is_file($database)) {
            unlink($database);
        }
    }
});

it('does not resolve a query cache for connection setup ordinary reads or cleanup', function (): void {
    $calls = 0;
    $connection = new Connection(ConnectionConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:']));
    $connection->setQueryCacheResolver(static function () use (&$calls): never {
        ++$calls;
        throw new RuntimeException('Unused query cache was initialized.');
    });

    expect($connection->isConnected())->toBeFalse()->and($calls)->toBe(0)
        ->and($connection->hasQueryCache())->toBeTrue();
    expect($connection->scalar('SELECT 1'))->toBe(1)->and($calls)->toBe(0);
    expect($connection->resetRuntimeStateForReuse())->toBeTrue()->and($calls)->toBe(0);
    $connection->disconnect();
    expect($calls)->toBe(0);
});

it('invalidates a shared cache on writes before its first cached read', function (): void {
    $connection = new Connection(ConnectionConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:']));
    $connection->statement('create table items (id integer primary key, value text not null)');
    $calls = 0;
    $cache = Cache::memory('deferred-write-' . bin2hex(random_bytes(4)));
    $connection->setQueryCacheResolver(static function () use (&$calls, $cache): CacheInterface {
        ++$calls;
        return $cache;
    });
    $connection->table('items')->insert(['id' => 1, 'value' => 'written']);
    expect($calls)->toBe(1);
    $cache->set('external-data', 'retained');
    $connection->disconnect();
    expect($connection->queryCache())->toBe($cache)
        ->and($cache->get('external-data'))->toBe('retained')
        ->and($calls)->toBe(1);
});

it('rejects invalid cache resolver results without retaining them', function (): void {
    $connection = new Connection(ConnectionConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:']));
    // Exercise the public runtime boundary with a deliberately invalid resolver.
    (new ReflectionMethod($connection, 'setQueryCacheResolver'))->invoke($connection, static fn(): stdClass => new stdClass());
    expect(fn() => $connection->queryCache())->toThrow(TypeError::class);
    $connection->setQueryCache(null);
    expect($connection->hasQueryCache())->toBeFalse();
    dblayerAssertRuntimeType($connection->queryCache(), CacheInterface::class);
});

it('resolves and shares a configured cache for cached reads and write invalidation', function (): void {
    $connection = new Connection(ConnectionConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:']));
    $connection->statement('create table items (id integer primary key, value text not null)');
    $connection->table('items')->insert(['id' => 1, 'value' => 'before']);
    $cache = Cache::memory('deferred-query-' . bin2hex(random_bytes(4)));
    $calls = 0;
    $connection->setQueryCacheResolver(static function () use (&$calls, $cache): CacheInterface {
        ++$calls;
        return $cache;
    });
    expect($calls)->toBe(0);
    $read = static fn(): ?array => $connection->table('items')->where('id', '=', 1)->cacheFor(60)->first();
    expect($read()['value'] ?? null)->toBe('before')->and($calls)->toBe(1)
        ->and($connection->queryCache())->toBe($cache);
    $connection->table('items')->where('id', '=', 1)->update(['value' => 'after']);
    expect($read()['value'] ?? null)->toBe('after')->and($calls)->toBe(1);
});

it('preserves explicit query cache replacement and clearing semantics', function (): void {
    $connection = new Connection(ConnectionConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:']));
    $connection->setQueryCacheResolver(static function (): CacheInterface {
        throw new RuntimeException('Replaced cache resolver must not run.');
    });
    $cache = Cache::memory('deferred-explicit-' . bin2hex(random_bytes(4)));
    $connection->setQueryCache($cache);
    expect($connection->queryCache())->toBe($cache);
    $connection->setQueryCache(null);
    expect($connection->queryCache())->not->toBe($cache);
});

it('retries a failed cache resolver and rejects recursive resolution', function (): void {
    $connection = new Connection(ConnectionConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:']));
    $cache = Cache::memory('deferred-retry-' . bin2hex(random_bytes(4)));
    $calls = 0;
    $failure = new RuntimeException('cache unavailable');
    $connection->setQueryCacheResolver(static function () use (&$calls, $cache, $failure): CacheInterface {
        if (++$calls === 1) {
            throw $failure;
        }
        return $cache;
    });
    expect(fn() => $connection->queryCache())->toThrow($failure)
        ->and($connection->queryCache())->toBe($cache)
        ->and($calls)->toBe(2);
    $connection->setQueryCacheResolver(static fn(): CacheInterface => $connection->queryCache());
    expect(fn() => $connection->queryCache())->toThrow(LogicException::class, 'Recursive query cache');
});

it('preserves shared cache entries on rolled back and duplicate atomic claims', function (bool $anyUnique): void {
    $connection = dblayerSeededQueryCacheConnection();
    $connection->setQueryCache(Cache::memory('claim-transaction-cache-' . bin2hex(random_bytes(4))));
    $read = $connection->table('cache_items')->orderBy('id')->cacheFor(60);
    expect($read->get())->toBe([['id' => 1]]);
    $reads = $connection->getStats()['reads'];
    expect(dblayerClaimCacheItem($connection->table('cache_items'), 1, $anyUnique))->toBeFalse()
        ->and($read->get())->toBe([['id' => 1]])
        ->and($connection->getStats()['reads'])->toBe($reads);

    $connection->beginTransaction();
    expect(dblayerClaimCacheItem($connection->table('cache_items'), 2, $anyUnique))->toBeTrue();
    $connection->rollbackTransaction();
    expect($read->get())->toBe([['id' => 1]])
        ->and($connection->getStats()['reads'])->toBe($reads);

    $connection->transaction(static function (Connection $active) use ($anyUnique): void {
        expect(dblayerClaimCacheItem($active->table('cache_items'), 2, $anyUnique))->toBeTrue();
    });
    expect($read->get())->toBe([['id' => 1], ['id' => 2]])
        ->and($connection->getStats()['reads'])->toBe($reads + 1);
})->with(['targeted' => [false], 'targetless' => [true]]);

it('retains a proven claim outcome when immediate cache resolution fails after native insertion', function (): void {
    $connection = dblayerSeededQueryCacheConnection();
    $connection->setQueryCacheResolver(static function (): never {
        $failure = new PDOException('private cache duplicate diagnostic');
        $failure->errorInfo = ['23000', 1062, 'private cache duplicate diagnostic'];

        throw $failure;
    });
    try {
        $connection->table('cache_items')->insertIfAbsent(['id' => 2], ['id']);
        throw new LogicException('Expected post-execution claim failure.');
    } catch (\Infocyph\DBLayer\Exceptions\QueryException $failure) {
        expect($failure->atomicClaimInserted())->toBeTrue()
            ->and($failure->nativeSqlState())->toBeNull()
            ->and($failure->nativeDriverCode())->toBeNull()
            ->and($failure->getMessage())->not->toContain('private cache duplicate diagnostic');
    }
    $connection->setQueryCache(null);
    expect($connection->table('cache_items')->count())->toBe(2)
        ->and($connection->table('cache_items')->insertIfAbsent(['id' => 2], ['id']))->toBeFalse();
});

it('publishes managed ownership before beginning observers and invalidates claim caches before committed observers', function (bool $anyUnique): void {
    $connection = dblayerSeededQueryCacheConnection();
    $connection->setQueryCache(Cache::memory('claim-transaction-observers'));
    $read = $connection->table('cache_items')->orderBy('id')->cacheFor(60);
    expect($read->get())->toBe([['id' => 1]]);
    $beginLevel = null;
    $committedRows = null;
    $begin = static function () use ($connection, &$beginLevel): void {
        $beginLevel = $connection->transactionLevel();
    };
    $committed = static function () use ($read, &$committedRows): void {
        $committedRows = $read->get();
    };
    Events::listen('db.transaction.beginning', $begin);
    Events::listen('db.transaction.committed', $committed);
    try {
        $connection->beginTransaction();
        expect($beginLevel)->toBe(1)
            ->and(dblayerClaimCacheItem($connection->table('cache_items'), 2, $anyUnique))->toBeTrue();
        $connection->commit();
        expect($committedRows)->toBe([['id' => 1], ['id' => 2]])
            ->and($connection->transactionLevel())->toBe(0);
    } finally {
        Events::forget('db.transaction.beginning', $begin);
        Events::forget('db.transaction.committed', $committed);
    }
})->with(['targeted' => [false], 'targetless' => [true]]);

it('notifies committed observers even if an after-commit callback fails', function (): void {
    $connection = dblayerSeededQueryCacheConnection();
    $seen = 0;
    $listener = static function () use (&$seen): void {
        ++$seen;
    };
    Events::listen('db.transaction.committed', $listener);
    try {
        $connection->beginTransaction();
        $connection->afterCommit(static function (): never {
            throw new RuntimeException('commit callback failed');
        });
        expect($connection->table('cache_items')->insertIfAbsent(['id' => 2], ['id']))->toBeTrue();
        expect(fn(): bool => $connection->commit())->toThrow(RuntimeException::class, 'commit callback failed');
        expect($seen)->toBe(1)
            ->and($connection->transactionLevel())->toBe(0)
            ->and($connection->table('cache_items')->count())->toBe(2);
    } finally {
        Events::forget('db.transaction.committed', $listener);
    }
});

it('isolates throwing transaction observers from transaction ownership and callback failures', function (): void {
    $connection = dblayerSeededQueryCacheConnection();
    Events::resetStats();
    $listener = static function (): never {
        $failure = new PDOException('observer is not a native transaction failure');
        $failure->errorInfo = ['40001', 5, 'observer failure'];

        throw $failure;
    };
    Events::listen('db.transaction.beginning', $listener);
    Events::listen('db.transaction.committed', $listener);
    $attempts = 0;
    try {
        $callback = static function (Connection $active) use (&$attempts): void {
            ++$attempts;
            expect($active->table('cache_items')->insertIfAbsent(['id' => 2], ['id']))->toBeTrue();
            $active->afterCommit(static function (): never {
                throw new RuntimeException('primary callback failure');
            });
        };
        expect(fn(): mixed => $connection->transaction($callback, 3))->toThrow(RuntimeException::class, 'primary callback failure');
        expect($attempts)->toBe(1)
            ->and($connection->transactionLevel())->toBe(0)
            ->and($connection->getPdo()->inTransaction())->toBeFalse()
            ->and($connection->table('cache_items')->count())->toBe(2)
            ->and(array_column(Events::getDiagnostics(), 'event'))->toBe(['db.transaction.beginning', 'db.transaction.committed']);
    } finally {
        Events::forget('db.transaction.beginning', $listener);
        Events::forget('db.transaction.committed', $listener);
        Events::resetStats();
    }
});

it('rejects atomic claims when an executing observer replaces the managed transaction frame', function (bool $anyUnique): void {
    $connection = dblayerSeededQueryCacheConnection();
    $connection->setQueryCache(Cache::memory('claim-frame-replacement'));
    $read = $connection->table('cache_items')->orderBy('id')->cacheFor(60);
    expect($read->get())->toBe([['id' => 1]]);
    $connection->beginTransaction();
    $listener = static function (QueryExecuting $event) use ($connection): void {
        if ($event->connection === $connection && str_starts_with(strtoupper($event->sql), 'INSERT')) {
            $connection->rollbackTransaction();
            $connection->beginTransaction();
        }
    };
    Events::listen('db.query.executing', $listener);

    try {
        expect(fn(): bool => dblayerClaimCacheItem($connection->table('cache_items'), 2, $anyUnique))
            ->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class, 'original writer or transaction ownership')
            ->and($connection->managedTransactionLevel())->toBe(1)
            ->and($connection->table('cache_items')->count())->toBe(1);
    } finally {
        Events::forget('db.query.executing', $listener);
        $connection->rollbackTransaction();
    }
    expect($read->get())->toBe([['id' => 1]])
        ->and(dblayerClaimCacheItem($connection->table('cache_items'), 2, $anyUnique))->toBeTrue()
        ->and($read->get())->toBe([['id' => 1], ['id' => 2]]);
})->with(['targeted' => [false], 'targetless' => [true]]);

it('rejects an atomic claim redirected into an observer-created native transaction', function (bool $anyUnique): void {
    $connection = dblayerSeededQueryCacheConnection();
    $pdo = $connection->getPdo();
    $listener = static function (QueryExecuting $event) use ($connection, $pdo): void {
        if ($event->connection === $connection && str_starts_with(strtoupper($event->sql), 'INSERT')) {
            $pdo->beginTransaction();
        }
    };
    Events::listen('db.query.executing', $listener);

    try {
        expect(fn(): bool => dblayerClaimCacheItem($connection->table('cache_items'), 2, $anyUnique))
            ->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class, 'original writer or transaction ownership')
            ->and($pdo->inTransaction())->toBeTrue()
            ->and($connection->table('cache_items')->count())->toBe(1);
    } finally {
        Events::forget('db.query.executing', $listener);
        $pdo->rollBack();
    }
    expect(dblayerClaimCacheItem($connection->table('cache_items'), 2, $anyUnique))->toBeTrue();
})->with(['targeted' => [false], 'targetless' => [true]]);

it('preserves the native claim outcome when a completed-query observer fails', function (bool $anyUnique, bool $inserted): void {
    $connection = dblayerSeededQueryCacheConnection();
    $connection->setQueryCache(Cache::memory('claim-completed-observer'));
    $read = $connection->table('cache_items')->orderBy('id')->cacheFor(60);
    expect($read->get())->toBe([['id' => 1]]);
    $id = $inserted ? 2 : 1;
    $calls = 0;
    $listener = static function (QueryExecuted $event) use ($connection, &$calls): void {
        if ($event->connection === $connection && str_starts_with(strtoupper($event->sql), 'INSERT')) {
            $calls++;
            throw new RuntimeException('private observer failure');
        }
    };
    Events::listen('db.query.executed', $listener);
    try {
        expect(dblayerClaimCacheItem($connection->table('cache_items'), $id, $anyUnique))->toBe($inserted);
    } finally {
        Events::forget('db.query.executed', $listener);
    }

    expect($calls)->toBe(1)
        ->and(array_column(Events::getDiagnostics(), 'error'))->toContain('private observer failure')
        ->and($read->get())->toBe($inserted ? [['id' => 1], ['id' => 2]] : [['id' => 1]])
        ->and(dblayerClaimCacheItem($connection->table('cache_items'), $id, $anyUnique))->toBeFalse();
})->with([false, true])->with([false, true]);

it('invalidates structured CTE, derived query, and union dependencies', function (): void {
    $connection = dblayerSeededQueryCacheConnection();
    $connection->setQueryCache(Cache::memory('structured-cache-dependency'));
    $connection->statement('CREATE TABLE cache_related (id INTEGER PRIMARY KEY)');
    $connection->table('cache_related')->insert(['id' => 1]);

    $derived = $connection->table('cache_items')
        ->whereIn('id', $connection->table('cache_related')->select('id'));
    $query = $connection->query()
        ->with('matching', $derived)
        ->fromSub($connection->table('matching')->select('id'), 'matches')
        ->union($connection->table('cache_related')->select('id'))
        ->cacheFor(60);
    expect($query->get())->toHaveCount(1);
    $queries = $connection->getStats()['queries'];
    expect($query->get())->toHaveCount(1)
        ->and($connection->getStats()['queries'])->toBe($queries);
    $connection->table('cache_related')->delete();
    expect($query->get())->toBe([]);
});

it('does not repopulate a tag invalidated while its native SELECT is in flight', function (): void {
    $connection = dblayerInstanceCachedSqliteConnection();
    $connection->setQueryCache(Cache::memory('cache-resolver-race'));
    $connection->statement('CREATE TABLE race_items (id INTEGER PRIMARY KEY, value TEXT)');
    $connection->table('race_items')->insert(['id' => 1, 'value' => 'before']);
    $listener = static function (QueryExecuted $event) use ($connection): void {
        if ($event->connection === $connection && str_contains(strtolower($event->sql), 'select') && str_contains($event->sql, 'race_items')) {
            $connection->table('race_items')->where('id', 1)->update(['value' => 'after']);
        }
    };

    Events::listen('db.query.executed', $listener);
    try {
        expect($connection->table('race_items')->cacheFor(60)->first()['value'] ?? null)->toBe('before');
    } finally {
        Events::forget('db.query.executed', $listener);
    }
    expect($connection->table('race_items')->cacheFor(60)->first()['value'] ?? null)->toBe('after');
});

it('shares explicit deployment dependencies across connections and guarded native writes', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'dblayer-shared-deps-');
    \PHPUnit\Framework\Assert::assertIsString($file);
    $config = ConnectionConfig::fromArray(['driver' => 'sqlite', 'database' => $file, 'cache_dependency_scope' => 'shared-test']);
    $reader = new Connection($config, 'read-alias');
    $writer = new Connection($config, 'write-alias');
    $cache = Cache::memory('cross-connection-cache');
    $reader->setQueryCache($cache);
    $writer->setQueryCache($cache);
    try {
        $writer->statement('CREATE TABLE shared_items (id INTEGER PRIMARY KEY, value TEXT)');
        $writer->table('shared_items')->insert(['id' => 1, 'value' => 'before']);
        $query = $reader->table('shared_items')->cacheFor(60);
        expect($query->first()['value'] ?? null)->toBe('before');
        $writer->statementWithDependencies('UPDATE shared_items SET value = ? WHERE id = ?', ['after', 1], ['shared_items']);
        expect($query->first()['value'] ?? null)->toBe('after')
            ->and($reader->cacheTableTag('shared_items'))->toBe($writer->cacheTableTag('shared_items'))
            ->and($reader->cacheScopeFingerprint())->not->toBe($writer->cacheScopeFingerprint());
    } finally {
        $reader->disconnect();
        $writer->disconnect();
        unlink($file);
    }
});

it('bypasses result cache after a native session changes table visibility', function (): void {
    $connection = dblayerInstanceCachedSqliteConnection();
    $connection->setQueryCache(Cache::memory('session-cache-visibility'));
    $connection->statement('CREATE TABLE visible_items (value TEXT)');
    $connection->table('visible_items')->insert(['value' => 'main']);
    $query = $connection->table('visible_items')->cacheFor(60);
    expect($query->first()['value'] ?? null)->toBe('main');
    $connection->unprepared('CREATE TEMP TABLE visible_items (value TEXT)');
    $connection->statement("INSERT INTO visible_items VALUES ('temporary')");
    expect($query->first()['value'] ?? null)->toBe('temporary');
});

it('serves fresh rows while a failed invalidation awaits retry', function (): void {
    $connection = dblayerInstanceCachedSqliteConnection();
    $connection->statement('CREATE TABLE recovery_items (value TEXT)');
    $connection->table('recovery_items')->insert(['value' => 'old']);

    $backing = Cache::memory('invalidation-recovery');
    $cache = $this->createMock(CacheInterface::class);
    $state = new class {
        public bool $available = false;
    };
    $cache->method('remember')->willReturnCallback($backing->remember(...));
    $cache->method('invalidateTags')->willReturnCallback(static function (array $tags) use ($state, $backing): bool {
        /** @var list<string> $tags */
        return $state->available && $backing->invalidateTags($tags);
    });
    $connection->setQueryCache($cache);
    $query = $connection->table('recovery_items')->cacheFor(60);
    expect($query->first()['value'] ?? null)->toBe('old');

    expect(fn() => $connection->table('recovery_items')->update(['value' => 'new']))
        ->toThrow(\Infocyph\DBLayer\Exceptions\CacheException::class, 'invalidation failed')
        ->and($query->first()['value'] ?? null)->toBe('new');

    $state->available = true;
    expect($query->first()['value'] ?? null)->toBe('new');
    $queries = $connection->getStats()['queries'];
    expect($query->first()['value'] ?? null)->toBe('new')
        ->and($connection->getStats()['queries'])->toBe($queries);
});
