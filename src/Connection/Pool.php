<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection;

use Infocyph\DBLayer\Exceptions\ConnectionException;

/**
 * Connection Pool Manager
 *
 * Manages a pool of database connections for efficient reuse:
 * - Connection pooling and recycling
 * - Maximum pool size limits
 * - Connection health checking
 * - Idle connection timeout
 * - Max lifetime per connection
 * - Pool statistics
 */
final class Pool
{
    /**
     * Default pool configuration.
     *
     * @var array{
     *   min_connections:int,
     *   max_connections:int,
     *   idle_timeout:int,
     *   max_lifetime:int,
     *   health_check_interval:int
     * }
     */
    private const array DEFAULTS = [
        'min_connections' => 1,
        'max_connections' => 10,
        'idle_timeout' => 60,
        'max_lifetime' => 3_600,
        'health_check_interval' => 30,
    ];

    /**
     * Max number of idle connections to probe per health-check run.
     */
    private const int HEALTH_CHECK_BATCH_SIZE = 5;

    /**
     * Connection configurations.
     *
     * @var array<string,ConnectionConfig>
     */
    private array $configs = [];

    /**
     * Pool of known connections (active + idle).
     *
     * @var array<string,array<int,array{connection:Connection,created_at:float,owner:?PoolManager}>>
     */
    private array $connections = [];

    /** @var array<string,true> */
    private array $draining = [];

    /**
     * Rolling cursor used to probe idle connections in batches.
     */
    private int $healthCursor = 0;

    /**
     * Pool of idle connections (subset of $connections).
     *
     * @var array<string,array<int,array{connection:Connection,idle_since:float}>>
     */
    private array $idle = [];

    /**
     * Last health check time.
     */
    private ?float $lastHealthCheck = null;

    /**
     * Pool configuration.
     *
     * @var array{
     *   min_connections:int,
     *   max_connections:int,
     *   idle_timeout:int,
     *   max_lifetime:int,
     *   health_check_interval:int
     * }
     */
    private array $poolConfig;

    /**
     * Pool statistics.
     *
     * @var array{
     *   created:int,
     *   reused:int,
     *   closed:int,
     *   health_checks:int,
     *   health_failures:int,
     *   exhausted:int,
     *   waited:int,
     *   timeouts:int
     * }
     */
    private array $stats = [
        'created' => 0,
        'reused' => 0,
        'closed' => 0,
        'health_checks' => 0,
        'health_failures' => 0,
        'exhausted' => 0,
        'waited' => 0,
        'timeouts' => 0,
    ];

    /**
     * Create a new connection pool.
     *
     * @param array<string,int> $poolConfig
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public function __construct(array $poolConfig = [])
    {
        $merged = array_merge(self::DEFAULTS, $poolConfig);

        $this->poolConfig = [
            'min_connections' => $merged['min_connections'],
            'max_connections' => $merged['max_connections'],
            'idle_timeout' => $merged['idle_timeout'],
            'max_lifetime' => $merged['max_lifetime'],
            'health_check_interval' => $merged['health_check_interval'],
        ];

        if ($this->poolConfig['max_connections'] <= 0) {
            throw ConnectionException::invalidConfiguration('Pool max_connections must be greater than zero.');
        }

        if ($this->poolConfig['min_connections'] < 0 || $this->poolConfig['min_connections'] > $this->poolConfig['max_connections']) {
            throw ConnectionException::invalidConfiguration('Pool min_connections must be between zero and max_connections.');
        }

        foreach (['idle_timeout', 'max_lifetime', 'health_check_interval'] as $key) {
            if ($this->poolConfig[$key] < 0) {
                throw ConnectionException::invalidConfiguration("Pool {$key} must be non-negative.");
            }
        }
    }

    /**
     * Add a connection configuration to the pool.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    public function addConfig(string $name, ConnectionConfig $config): void
    {
        // Check all ownership before removing any idle wrapper.
        if (count($this->connections[$name] ?? []) !== count($this->idle[$name] ?? [])) {
            throw ConnectionException::invalidConfiguration(
                "Cannot replace pool config [{$name}] while a connection is checked out.",
            );
        }
        $this->rotateConfig($name, $config);

        while (count($this->connections[$name] ?? []) < $this->poolConfig['min_connections'] && $this->canCreateConnection()) {
            $connection = $this->createConnection($name);
            $this->idle[$name][spl_object_id($connection)] = [
                'connection' => $connection,
                'idle_since' => self::clock(),
            ];
        }
    }

    /**
     * Close all connections in the pool.
     */
    public function closeAll(): void
    {
        foreach ($this->connections as $connections) {
            foreach ($connections as $data) {
                $data['connection']->retirePoolConnection();
            }
        }

        $this->connections = [];
        $this->idle = [];
    }

    /** @throws ConnectionException */
    public function drain(string $name = 'default'): void
    {
        if (!isset($this->configs[$name])) {
            throw ConnectionException::configNotFound($name);
        }
        $this->draining[$name] = true;
        $this->closeIdle($name);
    }

    /**
     * Get pool configuration.
     *
     * @return array<string,int>
     */
    public function getConfig(): array
    {
        return $this->poolConfig;
    }

    /** @throws ConnectionException|\InvalidArgumentException */
    public function getConnection(string $name = 'default', ?PoolManager $owner = null): Connection
    {
        $connection = $this->tryAcquisition($name, $owner);
        if ($connection === null) {
            $this->stats['exhausted']++;

            throw ConnectionException::poolExhausted($this->poolConfig['max_connections']);
        }

        return $connection;
    }

    /**
     * Get pool statistics.
     *
     * @return array<string,float|int>
     */
    public function getStats(): array
    {
        $totalConnections = array_sum(array_map(count(...), $this->connections));
        $idleCount = array_sum(array_map(count(...), $this->idle));

        $activeCount = $totalConnections - $idleCount;
        $max = $this->poolConfig['max_connections'];
        $utilization = ((float) $activeCount / (float) $max) * 100.0;

        return [
            'created' => $this->stats['created'],
            'reused' => $this->stats['reused'],
            'closed' => $this->stats['closed'],
            'health_checks' => $this->stats['health_checks'],
            'health_failures' => $this->stats['health_failures'],
            'exhausted' => $this->stats['exhausted'],
            'waited' => $this->stats['waited'],
            'timeouts' => $this->stats['timeouts'],
            'active_connections' => $activeCount,
            'idle_connections' => $idleCount,
            'total_connections' => $totalConnections,
            'max_connections' => $max,
            'pool_utilization' => $utilization,
        ];
    }

    /**
     * Perform health checks on idle connections.
     *
     * Uses Connection::isHealthy(), which delegates to HealthCheck when attached.
     */
    public function healthCheck(): void
    {
        $now = self::clock();

        if (!$this->shouldRunHealthCheck($now)) {
            return;
        }

        $this->lastHealthCheck = $now;
        $this->stats['health_checks']++;

        $candidates = $this->collectHealthCheckCandidates();
        $total = \count($candidates);

        if ($total > 0) {
            $this->probeHealthCheckBatch($candidates, $total);
        } else {
            $this->healthCursor = 0;
        }

        // Remove stale idle connections.
        $this->removeStaleIdleConnections();
    }

    /**
     * @internal
     */
    public function recordAcquisition(bool $timedOut): void
    {
        $this->stats[$timedOut ? 'timeouts' : 'waited']++;
    }

    /**
     * Release a connection back to the pool.
     *
     * The optional owner is reserved for PoolManager-mediated releases.
     *
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    public function releaseConnection(string $name, Connection $connection, ?PoolManager $owner = null, bool $renew = false): void
    {
        $connectionId = spl_object_id($connection);

        if (!isset($this->connections[$name][$connectionId])) {
            throw ConnectionException::invalidConfiguration('Cannot release a foreign connection into the pool.');
        }

        if (isset($this->idle[$name][$connectionId])) {
            throw ConnectionException::invalidConfiguration('Cannot release an already idle connection.');
        }

        if ($this->connections[$name][$connectionId]['owner'] !== $owner) {
            throw ConnectionException::invalidConfiguration('Cannot release a connection owned by another checkout API.');
        }

        $entry = $this->connections[$name][$connectionId];
        if (!$connection->resetRuntimeStateForReuse() || !$this->canReuse($name, $connection, $entry['created_at'])) {
            $this->removeConnection($name, $connection);

            return;
        }

        if ($renew) {
            $connection = $connection->renewPoolConnection();
            $this->attachHealthCheck($connection);
            unset($this->connections[$name][$connectionId]);
            $connectionId = spl_object_id($connection);
        }
        $this->connections[$name][$connectionId] = ['connection' => $connection, 'created_at' => $entry['created_at'], 'owner' => null];

        $this->idle[$name][$connectionId] = [
            'connection' => $connection,
            'idle_since' => self::clock(),
        ];
    }

    /**
     * Remove a connection from the pool.
     */
    public function removeConnection(string $name, Connection $connection): void
    {
        $connectionId = spl_object_id($connection);

        unset($this->connections[$name][$connectionId], $this->idle[$name][$connectionId]);

        // Disconnect underlying connection.
        $connection->retirePoolConnection();
        $this->stats['closed']++;
    }

    /**
     * Reset pool statistics.
     */
    public function resetStats(): void
    {
        $this->stats = [
            'created' => 0,
            'reused' => 0,
            'closed' => 0,
            'health_checks' => 0,
            'health_failures' => 0,
            'exhausted' => 0,
            'waited' => 0,
            'timeouts' => 0,
        ];
    }

    /**
     * Switch only future checkouts to new credentials and retire old handles on release.
     * @throws ConnectionException
     */
    public function rotateConfig(string $name, ConnectionConfig $config): void
    {
        PoolSessionBaseline::assertConfiguration($config);
        $this->configs[$name] = clone $config;
        unset($this->draining[$name]);
        $this->closeIdle($name);
    }

    /**
     * @internal
     * @throws ConnectionException|\InvalidArgumentException
     */
    public function tryAcquisition(string $name, ?PoolManager $owner): ?Connection
    {
        if (!isset($this->configs[$name])) {
            throw ConnectionException::configNotFound($name);
        }
        $this->assertOpen($name);
        $connection = $this->getIdleConnection($name);
        $this->assertOpen($name);
        if ($connection !== null) {
            $this->stats['reused']++;
        } elseif ($this->canCreateConnection() || $this->reclaimIdleConnection($name)) {
            $connection = $this->createConnection($name);
        } else {
            return null;
        }
        $this->connections[$name][spl_object_id($connection)]['owner'] = $owner;

        return $connection;
    }

    /**
     * Open distinct primary PDO handles up to the requested ready target.
     *
     * This is host-invoked warmup only; it does not install timers or own a
     * worker/event-loop lifecycle. Active connected leases count toward target.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    public function warmUp(string $name = 'default', ?int $target = null): int
    {
        if (!isset($this->configs[$name])) {
            throw ConnectionException::configNotFound($name);
        }

        $target ??= $this->poolConfig['min_connections'];
        if ($target < 0 || $target > $this->poolConfig['max_connections']) {
            throw ConnectionException::invalidConfiguration(
                'Pool warmup target must be between zero and max_connections.',
            );
        }

        $this->removeStaleIdleConnections();
        $ready = $this->activeConnectedCount($name);

        if ($ready >= $target) {
            return $ready;
        }

        $held = [];

        try {
            while ($ready < $target) {
                $connection = $this->getConnection($name);
                $held[] = $connection;

                if (!$connection->isConnected()) {
                    $connection->getPdo();
                }

                $ready++;
            }
        } finally {
            foreach ($held as $connection) {
                $this->releaseConnection($name, $connection);
            }
        }

        return $ready;
    }

    private static function clock(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

    private function activeConnectedCount(string $name): int
    {
        $ready = 0;

        foreach ($this->connections[$name] ?? [] as $id => $data) {
            if (!isset($this->idle[$name][$id]) && $data['connection']->isConnected()) {
                $ready++;
            }
        }

        return $ready;
    }

    /** @throws ConnectionException */
    private function assertOpen(string $name): void
    {
        if (isset($this->draining[$name])) {
            throw ConnectionException::invalidConfiguration('Connection pool is draining.');
        }
    }

    /** @throws \InvalidArgumentException */
    private function attachHealthCheck(Connection $connection): void
    {
        $connection->attachHealthCheck(
            new HealthCheck($connection, [
                'check_interval' => $this->poolConfig['health_check_interval'],
            ]),
        );
    }

    /**
     * Check if we can create a new connection.
     */
    private function canCreateConnection(): bool
    {
        $totalConnections = 0;

        foreach ($this->connections as $connections) {
            $totalConnections += count($connections);
        }

        return $totalConnections < $this->poolConfig['max_connections'];
    }

    private function canReuse(string $name, Connection $connection, float $createdAt): bool
    {
        return (!$connection->isConnected() || $connection->isHealthy())
            && isset($this->connections[$name][spl_object_id($connection)])
            && !isset($this->draining[$name])
            && $connection->getConfig() === $this->configs[$name]
            && !$this->lifetimeExpired($createdAt, self::clock());
    }

    private function closeIdle(string $name): void
    {
        foreach ($this->idle[$name] ?? [] as $data) {
            $this->removeConnection($name, $data['connection']);
        }
    }

    /**
     * @return list<array{name:string,connection:Connection}>
     */
    private function collectHealthCheckCandidates(): array
    {
        $candidates = [];

        foreach ($this->idle as $name => $connections) {
            foreach ($connections as $data) {
                if (!$data['connection']->isConnected()) {
                    continue;
                }

                $candidates[] = [
                    'name' => $name,
                    'connection' => $data['connection'],
                ];
            }
        }

        return $candidates;
    }

    /**
     * Create a new connection.
     *
     * Each pooled connection gets its own HealthCheck instance
     * tuned with the pool's health_check_interval.
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    private function createConnection(string $name): Connection
    {
        $config = $this->configs[$name];
        $connection = new Connection($config, $name);
        $connection->markPoolManaged();

        // Attach HealthCheck monitor tuned with pool config.
        $this->attachHealthCheck($connection);

        $connectionId = spl_object_id($connection);

        $this->connections[$name] ??= [];

        $this->connections[$name][$connectionId] = [
            'connection' => $connection,
            'created_at' => self::clock(),
            'owner' => null,
        ];

        $this->stats['created']++;

        return $connection;
    }

    /**
     * Get an idle connection from the pool.
     */
    private function getIdleConnection(string $name): ?Connection
    {
        while (($connectionId = array_key_first($this->idle[$name] ?? [])) !== null) {
            $data = $this->idle[$name][$connectionId];
            $now = self::clock();
            // Reserve this slot before checking the native connection.
            unset($this->idle[$name][$connectionId]);
            if (!$this->idleConnectionExpired($name, $connectionId, $data['idle_since'], $now)
                && $this->canReuse($name, $data['connection'], $this->connections[$name][$connectionId]['created_at'])) {
                return $data['connection'];
            }
            $this->removeConnection($name, $data['connection']);
        }

        return null;
    }

    private function idleConnectionExpired(string $name, int $id, float $idleSince, float $now): bool
    {
        $idleExpired = $this->poolConfig['idle_timeout'] > 0
            && ($now - $idleSince) >= $this->poolConfig['idle_timeout'];

        $createdAt = $this->connections[$name][$id]['created_at'] ?? $now;

        return $idleExpired || $this->lifetimeExpired($createdAt, $now);
    }

    private function lifetimeExpired(float $createdAt, float $now): bool
    {
        return $this->poolConfig['max_lifetime'] > 0 && ($now - $createdAt) >= $this->poolConfig['max_lifetime'];
    }

    /**
     * @param list<array{name:string,connection:Connection}> $candidates
     */
    private function probeHealthCheckBatch(array $candidates, int $total): void
    {
        $batchSize = \min(self::HEALTH_CHECK_BATCH_SIZE, $total);

        for ($i = 0; $i < $batchSize; $i++) {
            $index = ($this->healthCursor + $i) % $total;
            $item = $candidates[$index];
            $name = $item['name'];
            $connection = $item['connection'];
            $id = spl_object_id($connection);
            $idle = $this->idle[$name][$id] ?? null;
            if ($idle === null) {
                continue;
            }

            // Reserve the wrapper during a potentially interleaved native probe.
            unset($this->idle[$name][$id]);
            if (!$this->canReuse($name, $connection, $this->connections[$name][$id]['created_at'])) {
                $this->removeConnection($name, $connection);
                $this->stats['health_failures']++;
            } else {
                $this->idle[$name][$id] = $idle;
            }
        }

        $this->healthCursor = ($this->healthCursor + $batchSize) % $total;
    }

    private function reclaimIdleConnection(string $requestedName): bool
    {
        foreach ($this->idle as $name => $connections) {
            if ($name === $requestedName || $connections === []) {
                continue;
            }

            $first = reset($connections);
            $this->removeConnection($name, $first['connection']);

            return true;
        }

        return false;
    }

    /**
     * Remove stale idle connections.
     */
    private function removeStaleIdleConnections(): void
    {
        $now = self::clock();

        foreach ($this->idle as $name => $connections) {
            foreach ($connections as $id => $data) {
                if ($this->idleConnectionExpired($name, $id, $data['idle_since'], $now)) {
                    $this->removeConnection($name, $data['connection']);
                }
            }
        }
    }

    private function shouldRunHealthCheck(float $now): bool
    {
        if ($this->poolConfig['health_check_interval'] === 0) {
            return false;
        }

        if ($this->lastHealthCheck === null) {
            return true;
        }

        $elapsed = $now - $this->lastHealthCheck;

        return $elapsed >= $this->poolConfig['health_check_interval'];
    }
}
