<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\Connection\Pool;
use Infocyph\DBLayer\Connection\PoolManager;

/**
 * @param array<string,mixed> $overrides
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \InvalidArgumentException
 */
function dblayerRuntimeIsolationPoolManager(int $maxConnections = 2, array $overrides = []): PoolManager
{
    $pool = new Pool([
        'min_connections' => 0,
        'max_connections' => $maxConnections,
    ]);
    $pool->addConfig('default', ConnectionConfig::fromArray(dblayerStringKeyedConfig(array_replace_recursive([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ], $overrides))));

    return new PoolManager($pool);
}

it('keeps interleaved fiber checkouts on distinct active connections', function (): void {
    $manager = dblayerRuntimeIsolationPoolManager(2);
    $ids = [];

    $first = new Fiber(static function () use ($manager, &$ids): void {
        $lease = $manager->checkout();
        $ids['first'] = spl_object_id($lease->connection());
        \PHPUnit\Framework\Assert::assertNull(Fiber::suspend());
        $lease->release();
    });
    $second = new Fiber(static function () use ($manager, &$ids): void {
        $lease = $manager->checkout();
        $ids['second'] = spl_object_id($lease->connection());
        \PHPUnit\Framework\Assert::assertNull(Fiber::suspend());
        $lease->release();
    });

    $first->start();
    $second->start();

    $firstId = $ids['first'] ?? null;
    $secondId = $ids['second'] ?? null;
    \PHPUnit\Framework\Assert::assertIsInt($firstId);
    \PHPUnit\Framework\Assert::assertIsInt($secondId);
    expect($firstId)->not->toBe($secondId)
        ->and($manager->getPool()->getStats()['active_connections'])->toBe(2);

    $first->resume();

    expect($manager->getPool()->getStats()['active_connections'])->toBe(1);

    $second->resume();

    expect($manager->getPool()->getStats()['active_connections'])->toBe(0)
        ->and($manager->getPool()->getStats()['idle_connections'])->toBe(2);
});

it('clears sticky routing and query deadlines before reusing a pooled wrapper', function (): void {
    $manager = dblayerRuntimeIsolationPoolManager(1, [
        'sticky' => true,
    ]);
    $first = $manager->checkout();
    $connection = $first->connection();

    $connection->statement('create table runtime_items (id integer primary key, value text not null)');
    $connection->table('runtime_items')->insert(['id' => 1, 'value' => 'one']);
    $connection->setQueryDeadlineAt(microtime(true) - 1.0);

    expect($connection->hasStickyWrite())->toBeTrue();

    $firstId = spl_object_id($connection);
    $first->release();

    $second = $manager->checkout();
    $reused = $second->connection();

    expect(spl_object_id($reused))->not->toBe($firstId)
        ->and(fn(): mixed => $connection->scalar('select 1'))->toThrow(\Infocyph\DBLayer\Exceptions\ConnectionException::class, 'no longer active')
        ->and($reused->hasStickyWrite())->toBeFalse()
        ->and(dblayerTestInt($reused->scalar('select 1')))->toBe(1);

    $second->release();
});

it('restores SQLite constraint enforcement before returning a handle to the idle pool', function (): void {
    $manager = dblayerRuntimeIsolationPoolManager(1);
    $first = $manager->checkout();
    $connection = $first->connection();
    $pdo = $connection->getPdo();
    $connection->statement('CREATE TABLE retained_parent (id INTEGER PRIMARY KEY)');
    $connection->statement('CREATE TABLE retained_child (parent_id INTEGER REFERENCES retained_parent(id), quantity INTEGER CHECK (quantity >= 0))');
    $pdo->exec('PRAGMA foreign_keys = OFF');
    $pdo->exec('PRAGMA ignore_check_constraints = ON');
    $first->release();

    $second = $manager->checkout();
    try {
        $reused = $second->connection();
        expect($reused->getPdo())->toBe($pdo)
            ->and(fn(): bool => $reused->table('retained_child')->insert(['parent_id' => 1, 'quantity' => 1]))
            ->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        $reused->table('retained_parent')->insert(['id' => 1]);
        expect(fn(): bool => $reused->table('retained_child')->insert(['parent_id' => 1, 'quantity' => -1]))
            ->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        expect($reused->table('retained_child')->count())->toBe(0);
    } finally {
        $second->release();
    }
});

it('discards a pooled wrapper released with an active transaction', function (): void {
    $manager = dblayerRuntimeIsolationPoolManager(1);
    $first = $manager->checkout();
    $connection = $first->connection();
    $connection->statement('create table transaction_items (id integer primary key, value text not null)');
    $connection->beginTransaction();
    $connection->table('transaction_items')->insert(['id' => 1, 'value' => 'uncommitted']);
    $firstId = spl_object_id($connection);

    $first->release();

    expect($manager->getPool()->getStats()['active_connections'])->toBe(0)
        ->and($manager->getPool()->getStats()['idle_connections'])->toBe(0);

    $second = $manager->checkout();

    expect(spl_object_id($second->connection()))->not->toBe($firstId);

    $second->release();
});

it('warms distinct PDO handles and retains them for worker reuse', function (): void {
    $pool = new Pool([
        'min_connections' => 2,
        'max_connections' => 3,
    ]);
    $pool->addConfig('default', ConnectionConfig::fromArray([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ]));
    $manager = new PoolManager($pool);

    expect($pool->getStats()['total_connections'])->toBe(2)
        ->and($manager->warmUp())->toBe(2);

    $first = $manager->checkout();
    $second = $manager->checkout();
    $firstPdo = spl_object_id($first->connection()->getPdo());
    $secondPdo = spl_object_id($second->connection()->getPdo());

    expect($firstPdo)->not->toBe($secondPdo);

    $first->release();
    $second->release();

    $reused = $manager->checkout();
    $reusedPdo = spl_object_id($reused->connection()->getPdo());

    expect([$firstPdo, $secondPdo])->toContain($reusedPdo)
        ->and($pool->getStats()['total_connections'])->toBe(2);

    $reused->release();
});

it('reconciles expired idle handles before reporting warm readiness', function (): void {
    $pool = new Pool([
        'min_connections' => 1,
        'max_connections' => 1,
        'idle_timeout' => 1,
    ]);
    $pool->addConfig('main', ConnectionConfig::fromArray([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ]));
    $manager = new PoolManager($pool);

    expect($manager->warmUp('main'))->toBe(1);

    $lease = $manager->checkout('main');
    $oldPdo = $lease->connection()->getPdo();
    $lease->release();

    $idleProperty = new ReflectionProperty($pool, 'idle');
    /** @var array<string,array<int,array{connection:\Infocyph\DBLayer\Connection\Connection,idle_since:float}>> $idle */
    $idle = $idleProperty->getValue($pool);
    foreach ($idle['main'] as &$data) {
        $data['idle_since'] = (float) (hrtime(true) / 1_000_000_000) - 2.0;
    }
    unset($data);
    $idleProperty->setValue($pool, $idle);

    expect($manager->warmUp('main'))->toBe(1);

    $replacement = $manager->checkout('main');

    expect($replacement->connection()->isConnected())->toBeTrue()
        ->and($replacement->connection()->getPdo())->not->toBe($oldPdo);

    $replacement->release();
});

it('bounds explicit pool warmup by configured capacity', function (): void {
    $manager = dblayerRuntimeIsolationPoolManager(2);

    expect(fn(): int => $manager->warmUp(target: 3))
        ->toThrow(\Infocyph\DBLayer\Exceptions\ConnectionException::class, 'warmup target');
});

it('honors a host-owned deadline and pause while an exclusive slot is busy', function (): void {
    $manager = dblayerRuntimeIsolationPoolManager(1);
    $first = $manager->checkout();
    $pdo = $first->connection()->getPdo();
    $fiber = new Fiber(static function () use ($manager): \Infocyph\DBLayer\Connection\ConnectionLease {
        return $manager->checkout(deadline: (float) (hrtime(true) / 1_000_000_000) + 2.0, pause: static function (int $microseconds): void {
            Fiber::suspend($microseconds);
        });
    });

    expect($fiber->start())->toBeGreaterThan(0);
    $first->release();
    $fiber->resume();
    $next = $fiber->getReturn();
    \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\DBLayer\Connection\ConnectionLease::class, $next);
    expect($next->connection()->getPdo())->toBe($pdo)
        ->and(fn() => $manager->checkout(deadline: (float) (hrtime(true) / 1_000_000_000) - 1.0))->toThrow(
            \Infocyph\DBLayer\Exceptions\ConnectionException::class,
            'deadline expired',
        )
        ->and($manager->getPool()->getStats()['waited'])->toBe(1)
        ->and($manager->getPool()->getStats()['timeouts'])->toBe(1);
    $next->release();
});

it('drains idle capacity and rotates future leases without replacing existing owners', function (): void {
    $manager = dblayerRuntimeIsolationPoolManager(2);
    $pool = $manager->getPool();
    $old = $manager->checkout();
    $connection = $old->connection();
    $pdo = $connection->getPdo();
    $connection->statement('CREATE TABLE old_generation (id INTEGER)');
    $pool->drain();

    expect(fn() => $manager->checkout())->toThrow(\Infocyph\DBLayer\Exceptions\ConnectionException::class, 'draining')
        ->and($connection->getPdo())->toBe($pdo);

    $pool->rotateConfig('default', $connection->getConfig());
    $new = $manager->checkout();
    try {
        expect($new->connection()->getPdo())->not->toBe($pdo)
            ->and($connection->getPdo())->toBe($pdo);
        $old->release();
        expect(fn() => $connection->getPdo())->toThrow(\Infocyph\DBLayer\Exceptions\ConnectionException::class, 'no longer active')
            ->and($pool->getStats()['closed'])->toBe(1);
    } finally {
        $new->release();
    }
});
