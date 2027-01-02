<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Benchmarks;

require_once __DIR__ . '/RequiresSqlite.php';

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\Connection\Pool;
use Infocyph\DBLayer\Connection\PoolManager;
use PhpBench\Attributes as Bench;

/**
 * PHPBench-discovered benchmark entry point.
 *
 * @api
 */
#[Bench\BeforeMethods(['setUpBeforeSubject'])]
#[Bench\Iterations(8)]
#[Bench\Revs(100)]
#[Bench\Warmup(2)]
#[Bench\OutputTimeUnit('microseconds', 2)]
#[RequiresSqlite]
final class RuntimeLifecycleBench
{
    private static ?Connection $cachedConnection = null;

    private static int $cacheMissSequence = 0;

    private static int $claimSequence = 1;

    private static ?ConnectionConfig $config = null;

    private static ?Connection $dedicatedConnection = null;

    private static bool $initialized = false;

    private static ?PoolManager $poolManager = null;

    /**
     * @throws \Throwable
     */
    public function benchAtomicClaimDuplicate(): void
    {
        if (self::dedicatedConnection()->table('runtime_claims')->insertIfAbsent(['id' => 1, 'value' => 'duplicate'], ['id'])) {
            throw new \LogicException('Unexpected benchmark mutation outcome.');
        }
    }

    /**
     * @throws \Throwable
     */
    public function benchAtomicClaimInsert(): void
    {
        if (!self::dedicatedConnection()->table('runtime_claims')->insertIfAbsent(['id' => ++self::$claimSequence, 'value' => 'new'], ['id'])) {
            throw new \LogicException('Unexpected benchmark mutation outcome.');
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     */
    public function benchConstructConnection(): void
    {
        new Connection(self::config(), 'construct');
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function benchInstanceQueryCacheHit(): void
    {
        self::cachedConnection()
            ->table('runtime_items')
            ->where('id', '=', 1)
            ->cacheFor(60)
            ->cacheKey('runtime.hit')
            ->get();
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function benchInstanceQueryCacheMiss(): void
    {
        self::cachedConnection()
            ->table('runtime_items')
            ->where('id', '=', 1)
            ->cacheFor(60)
            ->cacheKey('runtime.miss.' . ++self::$cacheMissSequence)
            ->get();
    }

    /**
     * @throws \Throwable
     */
    public function benchLegacySingleInsert(): void
    {
        if (!self::dedicatedConnection()->table('runtime_claims')->insert(['id' => ++self::$claimSequence, 'value' => 'new'])) {
            throw new \LogicException('Unexpected benchmark mutation outcome.');
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function benchOpenUseDisconnect(): void
    {
        $connection = new Connection(self::config(), 'open-use-disconnect');
        $connection->scalar('select 1');
        $connection->disconnect();
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function benchPoolCheckoutRelease(): void
    {
        $lease = self::poolManager()->checkout();
        $lease->release();
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function benchPoolCheckoutSelectRelease(): void
    {
        $lease = self::poolManager()->checkout();
        $lease->connection()->scalar('select 1');
        $lease->release();
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function benchPoolPreparedStatementReuse(): void
    {
        $lease = self::poolManager()->checkout();
        $lease->connection()->scalar('select ? as value', [42]);
        $lease->release();
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function benchPoolUsingSelect(): void
    {
        self::poolManager()->using(
            'default',
            static fn(Connection $connection): mixed => $connection->scalar('select 1'),
        );
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function benchWarmDedicatedSelect(): void
    {
        self::dedicatedConnection()->scalar('select 1');
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function benchWarmPreparedStatementReuse(): void
    {
        self::dedicatedConnection()->scalar('select ? as value', [42]);
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function setUpBeforeSubject(): void
    {
        if (self::$initialized) {
            return;
        }

        self::$config = ConnectionConfig::fromArray([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'statement_cache_enabled' => true,
            'statement_cache_size' => 64,
        ]);
        self::$dedicatedConnection = new Connection(self::config(), 'runtime-dedicated');
        self::$dedicatedConnection->scalar('select ? as value', [42]);
        self::$dedicatedConnection->statement('create table runtime_claims (id integer primary key, value text not null)');
        self::$dedicatedConnection->table('runtime_claims')->insert(['id' => 1, 'value' => 'winner']);

        $pool = new Pool([
            'min_connections' => 1,
            'max_connections' => 4,
        ]);
        $pool->addConfig('default', self::config());
        self::$poolManager = new PoolManager($pool);
        $warmLease = self::$poolManager->checkout();
        $warmLease->connection()->scalar('select ? as value', [42]);
        $warmLease->release();

        self::$cachedConnection = new Connection(self::config(), 'runtime-cache');
        self::$cachedConnection->setQueryCache(Cache::memory('dblayer-runtime-benchmark'));
        self::$cachedConnection->statement(
            'create table runtime_items (id integer primary key, value text not null)',
        );
        self::$cachedConnection->table('runtime_items')->insert([
            'id' => 1,
            'value' => 'one',
        ]);
        self::$cachedConnection
            ->table('runtime_items')
            ->where('id', '=', 1)
            ->cacheFor(60)
            ->cacheKey('runtime.hit')
            ->get();

        self::$initialized = true;
    }

    /**
     * @throws \LogicException
     */
    private static function cachedConnection(): Connection
    {
        return self::$cachedConnection ?? throw new \LogicException('Benchmark cache connection is not initialized.');
    }

    /**
     * @throws \LogicException
     */
    private static function config(): ConnectionConfig
    {
        return self::$config ?? throw new \LogicException('Benchmark configuration is not initialized.');
    }

    /**
     * @throws \LogicException
     */
    private static function dedicatedConnection(): Connection
    {
        return self::$dedicatedConnection ?? throw new \LogicException('Benchmark connection is not initialized.');
    }

    /**
     * @throws \LogicException
     */
    private static function poolManager(): PoolManager
    {
        return self::$poolManager ?? throw new \LogicException('Benchmark pool manager is not initialized.');
    }
}
