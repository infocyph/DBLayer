<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;

require_once __DIR__ . '/ReleaseEvidencePaths.php';
require_once __DIR__ . '/ReleaseHostResources.php';
require_once __DIR__ . '/ReleaseHostStartBarrier.php';
require_once __DIR__ . '/ReleaseRepositoryWorkload.php';

/**
 * @phpstan-type WorkerResult array{successes:int,errors:int,queries:int,reads:int,writes:int,peak_rss_bytes:int,peak_php_heap_bytes:int,pid:int,cpu_user_seconds:float,cpu_system_seconds:float,latency_ms:list<float>}
 */
final class ReleaseHostWorkload
{
    /** @var list<int> */
    private array $concurrencies;

    /**
     * @param list<int|string> $concurrencies
     * @throws InvalidArgumentException
     */
    public function __construct(
        private readonly string $project,
        private readonly string $output,
        private readonly float $durationSeconds,
        private readonly int $trials,
        private readonly string $revision,
        private readonly float $warmupSeconds,
        private readonly int $pair,
        array $concurrencies,
        private readonly bool $claimWorkload = false,
    ) {
        if (!is_finite($durationSeconds) || $durationSeconds < 1.0
            || !is_finite($warmupSeconds) || $warmupSeconds < 0.0) {
            throw new InvalidArgumentException('Workload durations must be finite and within their declared bounds.');
        }
        $this->concurrencies = array_values(array_unique(array_map('intval', $concurrencies)));
        if (array_any($this->concurrencies, static fn(int $concurrency): bool => $concurrency < 1)) {
            throw new InvalidArgumentException('Concurrency values must be positive.');
        }
    }

    /**
     * @throws RuntimeException
     * @throws InvalidArgumentException
     * @throws JsonException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function run(): void
    {
        ReleaseEvidencePaths::assertAutoloaded($this->project);

        if (!function_exists('pcntl_fork')) {
            throw new RuntimeException('The release workload requires ext-pcntl.');
        }

        $this->resetDataset();
        $runs = [];

        foreach ($this->concurrencies as $concurrency) {
            $this->warmUp($concurrency);

            for ($trial = 1; $trial <= $this->trials; $trial++) {
                $runs[] = $this->runTrial($concurrency, $trial);
            }
        }

        $payload = [
            'schema_version' => 2,
            'workload' => $this->claimWorkload ? 'dblayer-release-claims-v1' : 'dblayer-release-host-v2',
            'environment' => $this->environment(),
            'project' => basename($this->project),
            'revision' => $this->revision,
            'duration_seconds' => $this->durationSeconds,
            'trials' => $this->trials,
            'warmup_seconds' => $this->warmupSeconds,
            'concurrencies' => $this->concurrencies,
            'php_version' => PHP_VERSION,
            'runs' => $runs,
        ];

        $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents(ReleaseEvidencePaths::evidence($this->output), $encoded . PHP_EOL) === false) {
            throw new RuntimeException("Unable to write workload result: {$this->output}");
        }
    }

    /**
     * @return array<string,string>
     * @throws RuntimeException
     * @throws JsonException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function environment(): array
    {
        $extensions = [];
        foreach (get_loaded_extensions() as $extension) {
            $version = phpversion($extension);
            $extensions[$extension] = $version === false || $version === '' ? 'builtin' : $version;
        }
        ksort($extensions);
        $cpu = file_get_contents('/proc/cpuinfo');
        $connection = $this->connection('release-host-environment');
        try {
            $database = $connection->scalar('select version()');
            $client = $connection->getPdo()->getAttribute(PDO::ATTR_CLIENT_VERSION);
            if (!is_string($database) || !is_string($client)) {
                throw new RuntimeException('Unable to identify database server and native client.');
            }
        } finally {
            $connection->disconnect();
        }

        return [
            'php' => PHP_VERSION,
            'extensions' => json_encode($extensions, JSON_THROW_ON_ERROR),
            'os' => php_uname('s') . ' ' . php_uname('r'),
            'architecture' => php_uname('m'),
            'cpu' => is_string($cpu) && preg_match('/^model name\s*:\s*(.+)$/m', $cpu, $matches) === 1
                ? $matches[1] : php_uname('m'),
            'database' => $database . ' / client ' . $client,
            'dataset' => '2000-items-16-tenants-v1',
        ];
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    private function connection(string $name): Connection
    {
        return new Connection(ConnectionConfig::fromArray([
            'driver' => 'pgsql',
            'host' => releaseHostEnv('DBLAYER_PERF_HOST', '127.0.0.1'),
            'port' => (int) (releaseHostEnv('DBLAYER_PERF_PORT', '5432')),
            'database' => releaseHostEnv('DBLAYER_PERF_DATABASE', 'dblayer_perf'),
            'username' => releaseHostEnv('DBLAYER_PERF_USER', 'dblayer'),
            'password' => releaseHostEnv('DBLAYER_PERF_PASSWORD', 'dblayer'),
            'statement_cache_enabled' => true,
            'statement_cache_size' => 64,
        ]), $name);
    }

    /**
     * Measure a successful claim and a shared hot-key duplicate, followed by
     * removal of the worker-owned key so each transaction is repeatable.
     * @throws \Throwable
     */
    private function executeClaimRequest(Connection $connection, int $worker): void
    {
        $connection->transaction(static function (Connection $database) use ($worker): void {
            $id = 2_001 + $worker;
            $table = $database->table('release_perf_items');
            if (!$table->insertIfAbsent(['id' => $id, 'tenant_id' => 1, 'score' => 10, 'payload' => 'claim'], ['id'])) {
                throw new RuntimeException('Unexpected duplicate for a worker-owned claim key.');
            }
            if ($table->insertIfAbsent(['id' => 1, 'tenant_id' => 1, 'score' => 0, 'payload' => 'duplicate'], ['id'])) {
                throw new RuntimeException('Unexpected insertion for the shared seeded claim key.');
            }
            if ($database->table('release_perf_items')->where('id', '=', $id)->delete() !== 1) {
                throw new RuntimeException('Unable to remove worker-owned claim key.');
            }
        });
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws RuntimeException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function executeRequest(
        Connection $connection,
        int $worker,
        int $sequence,
        ReleaseRepositoryWorkload $repository,
    ): void
    {
        if ($this->claimWorkload) {
            $this->executeClaimRequest($connection, $worker);

            return;
        }

        $id = (($sequence * 17 + $worker * 29) % 2_000) + 1;
        $row = $connection->table('release_perf_items')->where('id', '=', $id)->first();
        if (($row['id'] ?? null) !== $id) {
            throw new RuntimeException('Point-read correctness mismatch.');
        }

        $rows = $connection->table('release_perf_items')
            ->where('id', '>=', $id)
            ->orderBy('id')
            ->limit(20)
            ->get();
        if ($rows === []) {
            throw new RuntimeException('Range-read correctness mismatch.');
        }

        $cached = $connection->table('release_perf_items')
            ->where('id', '=', $id)
            ->cacheFor(30)
            ->cacheKey('release.host.hit.' . $id)
            ->get();
        if (($cached[0]['id'] ?? null) !== $id) {
            throw new RuntimeException('Cached-read correctness mismatch.');
        }

        $connection->transaction(static function (Connection $database) use ($id): void {
            $count = $database->scalar('select count(*) from release_perf_items where id = ?', [$id]);
            if ($count !== 1 && $count !== '1') {
                throw new RuntimeException('Transactional-read correctness mismatch.');
            }

            $database->scalar('select score from release_perf_items where id = ?', [$id]);
        });

        $this->verifyStream($connection, $id);
        $repository->execute($rows, $worker, $sequence);

        if ($sequence % 20 === 0) {
            $ownedId = $worker + 1;
            $affected = $connection->table('release_perf_items')
                ->where('id', '=', $ownedId)
                ->update(['score' => ($sequence + $worker) % 100_000]);

            if ($affected !== 1) {
                throw new RuntimeException('Structured-write correctness mismatch.');
            }
        }

        if ($sequence % 25 === 0) {
            $connection->table('release_perf_items')
                ->where('id', '=', $id)
                ->cacheFor(30)
                ->cacheKey('release.host.miss.' . $worker . '.' . $sequence)
                ->get();
        }
    }

    /**
     * @throws RuntimeException
     * @throws \Throwable
     */
    private function verifyStream(Connection $connection, int $id): void
    {
        $streamed = 0;
        foreach ($connection->stream(
            'select id, score from release_perf_items where id >= ? order by id limit 10',
            [$id],
        ) as $streamRow) {
            if (!is_array($streamRow)) {
                throw new RuntimeException('Stream row shape mismatch.');
            }
            $streamed++;
        }

        if ($streamed < 1) {
            throw new RuntimeException('Stream correctness mismatch.');
        }

    }

    /**
     * @param list<WorkerResult> $workers
     * @return array<string,mixed>
     */
    private function aggregateWorkers(array $workers, int $concurrency, int $trial): array
    {
        $latencies = [];
        $successes = 0;
        $errors = 0;
        $queries = 0;
        $reads = 0;
        $writes = 0;
        $peakRss = 0;
        $peakHeap = 0;
        $cpuUser = 0.0;
        $cpuSystem = 0.0;
        $workerResources = [];

        foreach ($workers as $worker) {
            $successes += $worker['successes'];
            $errors += $worker['errors'];
            $queries += $worker['queries'];
            $reads += $worker['reads'];
            $writes += $worker['writes'];
            $peakRss += $worker['peak_rss_bytes'];
            $peakHeap += $worker['peak_php_heap_bytes'];
            $cpuUser += $worker['cpu_user_seconds'];
            $cpuSystem += $worker['cpu_system_seconds'];
            $workerResources[] = [
                'pid' => $worker['pid'],
                'peak_rss_bytes' => $worker['peak_rss_bytes'],
                'peak_php_heap_bytes' => $worker['peak_php_heap_bytes'],
            ];

            foreach ($worker['latency_ms'] as $latency) {
                $latencies[] = $latency;
            }
        }

        sort($latencies, SORT_NUMERIC);

        return [
            'concurrency' => $concurrency,
            'trial' => $this->pair > 0 ? $this->pair : $trial,
            'successful_requests' => $successes,
            'errors' => $errors,
            'successful_rps' => (float) $successes / $this->durationSeconds,
            'p50_ms' => $this->percentile($latencies, 0.50),
            'p95_ms' => $this->percentile($latencies, 0.95),
            'p99_ms' => $this->percentile($latencies, 0.99),
            'queries' => $queries,
            'reads' => $reads,
            'writes' => $writes,
            'peak_rss_bytes' => $peakRss,
            'connections' => $concurrency,
            'peak_php_heap_bytes' => $peakHeap,
            'cpu_user_seconds' => $cpuUser,
            'cpu_system_seconds' => $cpuSystem,
            'worker_resource_peaks' => $workerResources,
        ];
    }

    /** @param list<float> $sorted */
    private function percentile(array $sorted, float $quantile): float
    {
        if ($sorted === []) {
            return 0.0;
        }

        $index = (int) floor((float) (count($sorted) - 1) * $quantile);

        return $sorted[$index];
    }

    /**
     * @throws RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function resetDataset(): void
    {
        $connection = $this->connection('release-host-setup');

        try {
            $connection->statement('drop table if exists release_perf_items');
            $connection->statement(
                'create table release_perf_items ('
                . 'id integer primary key, tenant_id integer not null, score integer not null, payload varchar(96) not null'
                . ')',
            );
            $connection->statement('create index release_perf_tenant_score on release_perf_items (tenant_id, score)');

            foreach (range(1, 2_000, 100) as $start) {
                $rows = [];

                foreach (range($start, min($start + 99, 2_000)) as $id) {
                    $rows[] = [
                        'id' => $id,
                        'tenant_id' => ($id % 16) + 1,
                        'score' => $id * 10,
                        'payload' => 'payload-' . $id,
                    ];
                }

                if (!$connection->table('release_perf_items')->insert($rows)) {
                    throw new RuntimeException('Unable to seed representative workload dataset.');
                }
            }
        } finally {
            $connection->disconnect();
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function warmUp(int $concurrency): void
    {
        if ($this->warmupSeconds <= 0.0) {
            return;
        }

        $connections = [];
        $repositories = [];
        try {
            for ($worker = 0; $worker < $concurrency; $worker++) {
                $connection = $this->connection('release-host-warmup-' . $worker);
                $connection->scalar('select 1');
                $connections[] = $connection;
                $repositories[] = new ReleaseRepositoryWorkload($connection);
            }

            $endAt = microtime(true) + $this->warmupSeconds;
            $sequence = 0;

            while (microtime(true) < $endAt) {
                foreach ($connections as $worker => $connection) {
                    $sequence++;
                    $this->executeRequest($connection, $worker, $sequence, $repositories[$worker]);
                }
            }
        } finally {
            foreach ($connections as $connection) {
                $connection->disconnect();
            }
        }
    }

    /**
     * @return array<string,mixed>
     * @throws RuntimeException
     * @throws JsonException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function runTrial(int $concurrency, int $trial): array
    {
        $directory = sys_get_temp_dir() . '/dblayer-release-host-' . ReleaseHostResources::pid() . '-' . $concurrency . '-' . $trial;
        if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException("Unable to create trial directory: {$directory}");
        }

        $barrier = new ReleaseHostStartBarrier($directory, $concurrency);
        $pids = [];

        for ($worker = 0; $worker < $concurrency; $worker++) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('Unable to fork release workload worker.');
            }

            if ($pid === 0) {
                $result = $this->runWorker($worker, $barrier);
                file_put_contents(
                    $directory . '/worker-' . $worker . '.json',
                    json_encode($result, JSON_THROW_ON_ERROR),
                );
                ReleaseHostResources::exitForkedWorker($result['errors'] === 0 ? 0 : 1);
            }

            $pids[] = $pid;
        }

        $resources = ReleaseHostResources::waitForWorkers($pids, $barrier->releaseIfReady(...));

        $workers = [];
        for ($worker = 0; $worker < $concurrency; $worker++) {
            $file = $directory . '/worker-' . $worker . '.json';
            $workers[] = $this->readWorkerResult($file);
            unlink($file);
            unlink($directory . '/worker-' . $worker . '.ready');
        }
        unlink($directory . '/start');
        rmdir($directory);

        $result = $this->aggregateWorkers($workers, $concurrency, $trial);
        $result['worker_process_failures'] = $resources['worker_process_failures'];
        $result['worker_peak_rss_bytes_sum'] = $result['peak_rss_bytes'];
        $result['peak_rss_bytes'] = $resources['peak_rss_bytes'];
        $result['resource_samples'] = $resources['resource_samples'];

        return $result;
    }

    /**
     * @return WorkerResult
     * @throws RuntimeException
     * @throws JsonException
     */
    private function readWorkerResult(string $file): array
    {
        $contents = file_get_contents($file);
        if (!is_string($contents) || $contents === '') {
            throw new RuntimeException("Missing worker result: {$file}.");
        }
        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException('Malformed worker result.');
        }
        $counts = [];
        foreach (['successes', 'errors', 'queries', 'reads', 'writes', 'peak_rss_bytes', 'peak_php_heap_bytes', 'pid'] as $metric) {
            $value = $decoded[$metric] ?? null;
            if (!is_int($value) || $value < 0) {
                throw new RuntimeException("Invalid worker metric: {$metric}.");
            }
            $counts[$metric] = $value;
        }
        $latencies = $decoded['latency_ms'] ?? null;
        if (!is_array($latencies) || !array_is_list($latencies)) {
            throw new RuntimeException('Missing worker latency samples.');
        }

        return [
            'successes' => $counts['successes'], 'errors' => $counts['errors'],
            'queries' => $counts['queries'], 'reads' => $counts['reads'], 'writes' => $counts['writes'],
            'peak_rss_bytes' => $counts['peak_rss_bytes'],
            'peak_php_heap_bytes' => $counts['peak_php_heap_bytes'],
            'pid' => $counts['pid'],
            'cpu_user_seconds' => $this->nonNegativeNumber($decoded['cpu_user_seconds'] ?? null, 'Missing worker CPU metric: cpu_user_seconds.'),
            'cpu_system_seconds' => $this->nonNegativeNumber($decoded['cpu_system_seconds'] ?? null, 'Missing worker CPU metric: cpu_system_seconds.'),
            'latency_ms' => $this->validateLatencies($latencies),
        ];
    }

    /**
     * @throws RuntimeException
     */
    private function nonNegativeNumber(mixed $value, string $error): float
    {
        if ((!is_float($value) && !is_int($value)) || !is_finite((float) $value) || $value < 0.0) {
            throw new RuntimeException($error);
        }

        return (float) $value;
    }

    /** @param list<mixed> $values
     * @throws RuntimeException
     * @return list<float> */
    private function validateLatencies(array $values): array
    {
        return array_map(fn(mixed $value): float => $this->nonNegativeNumber($value, 'Invalid worker latency sample.'), $values);
    }

    /**
     * @return WorkerResult
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     */
    private function runWorker(int $worker, ReleaseHostStartBarrier $barrier): array
    {
        $connection = $this->connection('release-host-' . $worker);
        $repository = new ReleaseRepositoryWorkload($connection);
        $successes = 0;
        $errors = 0;
        $latencies = [];
        $sequence = 0;

        try {
            $connection->scalar('select 1');

            $barrier->awaitRelease($worker);
            $cpuBefore = ReleaseHostResources::cpuTime();
            $endAt = microtime(true) + $this->durationSeconds;

            while (microtime(true) < $endAt) {
                $sequence++;
                $started = hrtime(true);

                try {
                    $this->executeRequest($connection, $worker, $sequence, $repository);
                    $successes++;
                } catch (Throwable) {
                    $errors++;
                }

                $elapsed = hrtime(true) - $started;
                $latencies[] = $elapsed / 1_000_000;
            }

            $stats = $connection->getStats();
            $cpuAfter = ReleaseHostResources::cpuTime();

            return [
                'successes' => $successes,
                'errors' => $errors,
                'latency_ms' => $latencies,
                'queries' => $stats['queries'],
                'reads' => $stats['reads'],
                'writes' => $stats['writes'],
                'peak_rss_bytes' => ReleaseHostResources::peakRssBytes(),
                'peak_php_heap_bytes' => memory_get_peak_usage(true),
                'pid' => ReleaseHostResources::pid(),
                'cpu_user_seconds' => $cpuAfter['user_seconds'] - $cpuBefore['user_seconds'],
                'cpu_system_seconds' => $cpuAfter['system_seconds'] - $cpuBefore['system_seconds'],
            ];
        } finally {
            $connection->disconnect();
        }
    }
}

/** @param array<array-key,mixed> $options
 * @throws InvalidArgumentException
 * @return non-empty-string */
function releaseHostRequiredOption(array $options, string $key): string
{
    $value = $options[$key] ?? null;

    $value = is_string($value) ? trim($value) : '';
    if ($value === '') {
        throw new InvalidArgumentException("Missing required --{$key} option.");
    }

    return $value;
}

/**
 * @param array<array-key,mixed> $options
 * @throws InvalidArgumentException
 */
function releaseHostNumericOption(array $options, string $key, int|float $default): int|float
{
    if (!array_key_exists($key, $options)) {
        return $default;
    }
    $value = $options[$key];
    if (!is_string($value) || !is_numeric($value)) {
        throw new InvalidArgumentException("Invalid numeric --{$key} option.");
    }
    $numeric = (float) $value;
    if (!is_finite($numeric)) {
        throw new InvalidArgumentException("Non-finite --{$key} option.");
    }

    return is_int($default) ? (int) $numeric : $numeric;
}

function releaseHostEnv(string $key, string $default): string
{
    $value = getenv($key);

    return $value === false || $value === '' ? $default : $value;
}

$options = getopt('', ['project:', 'output:', 'duration::', 'trials::', 'concurrency::', 'revision::', 'warmup::', 'pair::', 'claim']);
if ($options === false) {
    throw new InvalidArgumentException('Unable to parse command-line options.');
}
$project = ReleaseEvidencePaths::project(releaseHostRequiredOption($options, 'project'));

$output = ReleaseEvidencePaths::evidence(releaseHostRequiredOption($options, 'output'));
$duration = max(1.0, (float) releaseHostNumericOption($options, 'duration', 3.0));
$trials = max(1, (int) releaseHostNumericOption($options, 'trials', 3));
$concurrency = explode(',', releaseHostRequiredOption($options + ['concurrency' => '1,2,4'], 'concurrency'));

(new ReleaseHostWorkload(
    $project,
    $output,
    $duration,
    $trials,
    releaseHostRequiredOption($options, 'revision'),
    max(0.0, (float) releaseHostNumericOption($options, 'warmup', 1.0)),
    max(0, (int) releaseHostNumericOption($options, 'pair', 0)),
    $concurrency,
    array_key_exists('claim', $options),
))->run();
