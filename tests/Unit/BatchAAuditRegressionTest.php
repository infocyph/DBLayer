<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Exceptions\QueryException;
use Infocyph\DBLayer\Query\ConnectionRepository;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * @param array<string,mixed> $overrides
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \InvalidArgumentException
 */
function dblayerBatchAConnection(array $overrides = []): Connection
{
    return new Connection(ConnectionConfig::fromArray(dblayerStringKeyedConfig(array_replace_recursive([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ], $overrides))), 'batch-a');
}

/**
 * @param array<string,mixed> $overrides
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \Infocyph\DBLayer\Exceptions\SecurityException
 * @throws \Throwable
 * @throws \Infocyph\DBLayer\Exceptions\QueryException
 */
function dblayerBatchAPopulatedConnection(array $overrides = []): Connection
{
    $connection = dblayerBatchAConnection($overrides);
    $connection->statement('create table items (id integer primary key, tenant_id integer, value text)');
    $connection->insert('insert into items (id, tenant_id, value) values (?, ?, ?)', [1, 1, 'original']);
    $connection->resetRuntimeStateForReuse();

    return $connection;
}

it('rejects SQL syntax smuggled through structured aggregate identifiers', function (): void {
    $connection = dblayerBatchAPopulatedConnection([
        'security' => ['raw_sql_policy' => 'deny'],
    ]);

    expect(fn(): mixed => $connection->table('items')->aggregate('MAX(42) FROM items --'))
        ->toThrow(QueryException::class, 'Aggregate function must be a plain SQL function identifier')
        ->and(fn(): mixed => $connection->table('items')->aggregate('MAX', 'value'))->not->toThrow(QueryException::class)
        ->and($connection->table('items')->count('id'))->toBe(1);
});

it('rejects tenant conflicts and hook-driven tenant reassignment', function (): void {
    $connection = dblayerBatchAConnection();
    $connection->statement('create table items (id integer primary key, tenant_id integer, value text)');

    $repository = new class($connection) extends ConnectionRepository {
        #[\Override]
        protected function table(): string
        {
            return 'items';
        }
    };

    $scoped = $repository->forTenant(1);

    expect(fn() => $scoped->create(['id' => 1, 'tenant_id' => 2, 'value' => 'wrong']))
        ->toThrow(InvalidArgumentException::class, 'Tenant-scoped write cannot assign');

    $scoped->beforeCreate(static function (array $payload): array {
        $payload['tenant_id'] = 2;

        return $payload;
    });

    expect(fn() => $scoped->create(['id' => 2, 'value' => 'hooked']))
        ->toThrow(InvalidArgumentException::class, 'Tenant-scoped write cannot assign');

    $cleanRepository = new class($connection) extends ConnectionRepository {
        #[\Override]
        protected function table(): string
        {
            return 'items';
        }
    };
    $cleanRepository->forTenant(1)->create(['id' => 3, 'value' => 'owned']);

    expect(fn() => $cleanRepository->forTenant(1)->updateById(3, ['tenant_id' => 2]))
        ->toThrow(InvalidArgumentException::class, 'Tenant-scoped write cannot assign')
        ->and(fn() => $cleanRepository->forTenant(1)->upsert(
            ['id' => 4, 'tenant_id' => 2, 'value' => 'wrong'],
            ['id'],
        ))->toThrow(InvalidArgumentException::class, 'Tenant-scoped write cannot assign');
});

it('rejects tenant-scoped upsert contracts that can target another tenant', function (): void {
    $connection = dblayerBatchAConnection();
    $connection->statement(
        'create table tenant_items ('
        . 'id integer primary key, tenant_id integer not null, value text, '
        . 'unique (tenant_id, id))',
    );
    $connection->insert(
        'insert into tenant_items (id, tenant_id, value) values (?, ?, ?)',
        [7, 2, 'tenant-two'],
    );

    $repository = new class($connection) extends ConnectionRepository {
        #[\Override]
        protected function table(): string
        {
            return 'tenant_items';
        }
    };

    $scoped = $repository->forTenant(1);

    expect(fn() => $scoped->upsert(
        ['id' => 7, 'value' => 'changed-by-tenant-one'],
        ['id'],
        ['value'],
    ))->toThrow(InvalidArgumentException::class, 'requires the tenant column')
        ->and(fn() => $scoped->upsert(
            ['id' => 7, 'value' => 'changed-by-tenant-one'],
            ['tenant_id', 'id'],
            ['tenant_id', 'value'],
        ))->toThrow(InvalidArgumentException::class, 'cannot update the tenant column');

    try {
        $scoped->upsert(
            ['id' => 7, 'value' => 'changed-by-tenant-one'],
            ['tenant_id', 'id'],
            ['value'],
        );
    } catch (QueryException) {
        // SQLite rejects the unrelated primary-key conflict rather than
        // updating the foreign tenant row. That is the required safe outcome.
    }

    expect($connection->table('tenant_items')->where('id', '=', 7)->first())
        ->toBe(['id' => 7, 'tenant_id' => 2, 'value' => 'tenant-two']);

    $mysql = new Connection(ConnectionConfig::fromArray([
        'driver' => 'mysql',
        'host' => '127.0.0.1',
        'database' => 'unused',
        'username' => 'unused',
        'password' => 'unused',
    ]), 'mysql-policy');
    $mysqlRepository = new class($mysql) extends ConnectionRepository {
        #[\Override]
        protected function table(): string
        {
            return 'tenant_items';
        }
    };

    expect(fn() => $mysqlRepository->forTenant(1)->upsert(
        ['id' => 7, 'value' => 'unsafe'],
        ['tenant_id', 'id'],
        ['value'],
    ))->toThrow(InvalidArgumentException::class, 'not supported on MySQL/MariaDB');
});

it('versions cache identity across schema role and explicit security scope', function (): void {
    $first = new Connection(ConnectionConfig::fromArray([
        'driver' => 'pgsql',
        'host' => 'localhost',
        'database' => 'app',
        'username' => 'role_a',
        'password' => 'unused',
        'schema' => 'tenant_a',
        'cache_scope' => 'rls:a',
    ]), 'main');
    $second = new Connection(ConnectionConfig::fromArray([
        'driver' => 'pgsql',
        'host' => 'localhost',
        'database' => 'app',
        'username' => 'role_b',
        'password' => 'unused',
        'schema' => 'tenant_b',
        'cache_scope' => 'rls:b',
    ]), 'main');

    $firstTableTag = $first->cacheTableTag('items');
    $firstRecordTag = $first->cacheTableTag('items', 'id.i:1');

    expect($first->cacheScopeFingerprint())
        ->not->toBe($second->cacheScopeFingerprint())
        ->and($firstTableTag)->not->toBe($second->cacheTableTag('items'))
        ->and($firstRecordTag)->not->toBe($firstTableTag)
        ->and(strlen($firstTableTag))->toBeLessThanOrEqual(64)
        ->and(strlen($firstRecordTag))->toBeLessThanOrEqual(64);
});

it('shares dependency tags across visibility scopes while isolating result identities', function (): void {
    $first = new Connection(ConnectionConfig::fromArray([
        'driver' => 'pgsql',
        'host' => 'localhost',
        'database' => 'app',
        'username' => 'role_a',
        'password' => 'unused',
        'schema' => 'public',
        'cache_scope' => 'rls:a',
    ]), 'main');
    $second = new Connection(ConnectionConfig::fromArray([
        'driver' => 'pgsql',
        'host' => 'localhost',
        'database' => 'app',
        'username' => 'role_b',
        'password' => 'unused',
        'schema' => 'public',
        'cache_scope' => 'rls:b',
    ]), 'main');

    expect($first->cacheScopeFingerprint())->not->toBe($second->cacheScopeFingerprint())
        ->and($first->cacheDependencyFingerprint())->toBe($second->cacheDependencyFingerprint())
        ->and($first->cacheTableTag('items'))->toBe($second->cacheTableTag('items'));

    $isolated = new Connection(ConnectionConfig::fromArray([
        'driver' => 'pgsql',
        'host' => 'localhost',
        'database' => 'app',
        'username' => 'role_b',
        'password' => 'unused',
        'schema' => 'other',
        'cache_scope' => 'rls:b',
    ]), 'main');

    expect($first->cacheTableTag('items'))->not->toBe($isolated->cacheTableTag('items'));
});

it('invalidates shared table data across explicit cache visibility scopes', function (): void {
    $database = tempnam(sys_get_temp_dir(), 'dblayer-batch-a-scope-');
    expect($database)->not->toBeFalse();

    $reader = dblayerBatchAConnection([
        'database' => $database,
        'cache_scope' => 'reader',
    ]);
    $writer = dblayerBatchAConnection([
        'database' => $database,
        'cache_scope' => 'writer',
    ]);
    $cache = Cache::memory('dblayer-batch-a-cross-scope');
    $reader->setQueryCache($cache);
    $writer->setQueryCache($cache);

    try {
        $reader->statement('create table items (id integer primary key, tenant_id integer, value text)');
        $reader->insert('insert into items (id, tenant_id, value) values (?, ?, ?)', [1, 1, 'old']);
        $query = $reader->table('items')->where('id', '=', 1)->cacheFor(60);

        expect($query->get()[0]['value'])->toBe('old');

        $writer->table('items')->where('id', '=', 1)->update(['value' => 'new']);

        expect($query->get()[0]['value'])->toBe('new');
    } finally {
        $reader->disconnect();
        $writer->disconnect();

        if (is_file($database)) {
            unlink($database);
        }
    }
});

it('invalidates memoized cache identities when database or table prefix changes', function (): void {
    $connection = dblayerBatchAConnection([
        'cache_scope' => 'tenant-visible',
        'cache_dependency_scope' => 'deployment-a',
    ]);

    $initialScope = $connection->cacheScopeFingerprint();
    $initialDependency = $connection->cacheDependencyFingerprint();

    expect($connection->cacheScopeFingerprint())->toBe($initialScope)
        ->and($connection->cacheDependencyFingerprint())->toBe($initialDependency);

    $connection->setTablePrefix('tenant_');

    $prefixedScope = $connection->cacheScopeFingerprint();
    $prefixedDependency = $connection->cacheDependencyFingerprint();

    expect($prefixedScope)->not->toBe($initialScope)
        ->and($prefixedDependency)->not->toBe($initialDependency)
        ->and($connection->cacheScopeFingerprint())->toBe($prefixedScope)
        ->and($connection->cacheDependencyFingerprint())->toBe($prefixedDependency);

    $connection->setDatabaseName('memoized-cache-identity.sqlite');

    expect($connection->cacheScopeFingerprint())->not->toBe($prefixedScope)
        ->and($connection->cacheDependencyFingerprint())->not->toBe($prefixedDependency);
});

it('bypasses result cache inside externally owned PDO transactions', function (): void {
    $connection = dblayerBatchAPopulatedConnection();
    $connection->setQueryCache(Cache::memory('dblayer-batch-a-native-transaction'));
    $query = $connection->table('items')->cacheFor(60);

    expect($query->get()[0]['value'])->toBe('original');

    $pdo = $connection->getPdo();
    $pdo->beginTransaction();
    $pdo->exec("update items set value = 'uncommitted' where id = 1");

    expect($query->get()[0]['value'])->toBe('uncommitted')
        ->and(fn() => $connection->afterCommit(static function (): void {}))
        ->toThrow(ConnectionException::class, 'DBLayer-managed transaction ownership');

    $pdo->rollBack();

    expect($query->get()[0]['value'])->toBe('original');
});

it('rejects cache-aware DBLayer writes inside externally owned native transactions before mutation', function (): void {
    $connection = dblayerBatchAPopulatedConnection();
    $connection->setQueryCache(Cache::memory('dblayer-batch-a-native-write-policy'));
    $pdo = $connection->getPdo();
    $pdo->beginTransaction();

    try {
        expect(fn() => $connection->table('items')->where('id', '=', 1)->update(['value' => 'blocked']))
            ->toThrow(QueryException::class, 'externally owned native PDO transaction')
            ->and($connection->table('items')->where('id', '=', 1)->first()['value'] ?? null)->toBe('original');
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
});

it('invalidates schema cache through the exact connection owner', function (): void {
    $connection = dblayerBatchAPopulatedConnection();
    $connection->setQueryCache(Cache::memory('dblayer-batch-a-schema-owner'));
    $query = $connection->table('items')->cacheFor(60);

    expect($query->get()[0]['value'])->toBe('original');

    (new SchemaManager($connection))->drop('items');
    $connection->statement('create table items (id integer primary key, tenant_id integer, value text)');
    $connection->insert('insert into items (id, tenant_id, value) values (?, ?, ?)', [1, 1, 'replacement']);

    expect($query->get()[0]['value'])->toBe('replacement');
});

it('does not report a cooperative timeout after a completed mutation', function (): void {
    $connection = dblayerBatchAPopulatedConnection(['sticky' => true]);
    $connection->setQueryCache(Cache::memory('dblayer-batch-a-late-write'));
    $query = $connection->table('items')->cacheFor(60);

    expect($query->get()[0]['value'])->toBe('original');

    $connection->statement(
        'create trigger batch_a_update after update on items '
        . 'begin select length(randomblob(2000000)); end',
    );

    $affected = $connection->withQueryTimeoutMs(
        1,
        fn(): int => $connection->table('items')->where('id', '=', 1)->update(['value' => 'committed']),
    );

    expect($affected)->toBe(1)
        ->and($connection->hasStickyWrite())->toBeTrue()
        ->and($query->get()[0]['value'])->toBe('committed');
});

it('executes typed facade batch operations in order and rejects unsupported operation names', function (): void {
    DB::addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'batch_contract');
    try {
        $results = DB::batch([
            ['operation' => 'statement', 'sql' => 'create table batch_contract_items (id integer primary key, value text)'],
            ['operation' => 'insert', 'sql' => 'insert into batch_contract_items (id, value) values (?, ?)', 'bindings' => [1, 'initial']],
            ['operation' => 'update', 'sql' => 'update batch_contract_items set value = ? where id = ?', 'bindings' => ['changed', 1]],
            ['operation' => 'scalar', 'sql' => 'select value from batch_contract_items where id = ?', 'bindings' => [1]],
            ['operation' => 'delete', 'sql' => 'delete from batch_contract_items where id = ?', 'bindings' => [1]],
            ['operation' => 'scalar', 'sql' => 'select count(*) from batch_contract_items'],
        ], 'batch_contract');

        expect($results)->toBe([true, true, 1, 'changed', 1, 0]);
        expect(fn(): array => DB::batch([['operation' => 'unknown', 'sql' => 'select 1']], 'batch_contract'))
            ->toThrow(InvalidArgumentException::class);
    } finally {
        DB::disconnect('batch_contract');
    }
});

it('preserves statement execution and failure logging on the exposed executor', function (): void {
    $connection = dblayerBatchAPopulatedConnection();
    $executor = $connection->getExecutorInstance();
    $executor->enableQueryLog();

    expect($executor->statement('update items set value = ? where id = ?', ['observed', 1]))->toBeTrue()
        ->and($connection->scalar('select value from items where id = ?', [1]))->toBe('observed');
    expect(fn(): bool => $executor->statement('update missing_batch_table set value = ?', ['failure']))
        ->toThrow(QueryException::class);
    expect($executor->getFailedQueries())->toHaveCount(1);
});

/**
 * A signature-compatible named callback must still not be dispatched from a string.
 * @throws RuntimeException
 */
function dblayerUnexpectedNestedCallback(\Infocyph\DBLayer\Query\QueryBuilder $query): void
{
    throw new RuntimeException('Named callback must never run: ' . $query::class);
}

it('treats strings as raw SQL rather than callback names in subqueries and CTEs', function (): void {
    $connection = dblayerBatchAPopulatedConnection(['security' => ['raw_sql_policy' => 'deny']]);
    expect(fn() => $connection->query()->fromSub('strlen', 'derived'))
        ->toThrow(QueryException::class)
        ->and(fn() => $connection->table('items')->joinSub('strlen', 'derived', 'items.id', '=', 'derived.id'))
        ->toThrow(QueryException::class)
        ->and(fn() => $connection->query()->with('derived', 'strlen'))
        ->toThrow(QueryException::class)
        ->and(fn() => $connection->query()->withRecursive('derived', 'strlen'))
        ->toThrow(QueryException::class)
        ->and(fn() => $connection->table('items')->whereNested('dblayerUnexpectedNestedCallback'))
        ->toThrow(QueryException::class, 'Nested WHERE requires a Closure or invokable object.');

    expect($connection->table('items')->whereNested(static function (\Infocyph\DBLayer\Query\QueryBuilder $query): void {
        $query->where('id', 1);
    })->count())->toBe(1);
});

it('rejects malformed qualified identifiers and oversized wildcard qualifiers', function (): void {
    $connection = dblayerBatchAConnection();
    $query = $connection->table('items');
    foreach (['items.', 'items..id', "items\n"] as $identifier) {
        expect(fn() => \Infocyph\DBLayer\Security\Security::validateColumnName($identifier))->toThrow(\Infocyph\DBLayer\Exceptions\SecurityException::class)
            ->and(fn() => \Infocyph\DBLayer\Security\Security::validateTableName($identifier))->toThrow(\Infocyph\DBLayer\Exceptions\SecurityException::class);
    }
    expect(fn() => $query->select('items..*'))->toThrow(QueryException::class)
        ->and(fn() => $query->select(str_repeat('a', 65) . '.*'))->toThrow(QueryException::class)
        ->and($query->select('items.*')->toSql())->toContain('*');
});
