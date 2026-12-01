<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\DB;
use PHPUnit\Framework\Assert;

beforeEach(function (): void {
    DB::purge();
});
afterEach(function (): void {
    DB::purge();
});

/**
 * Read generated release evidence without treating failed reads or scalar JSON as a valid result.
 *
 * @return array<array-key,mixed>
 */
function dblayerReadReleaseEvidence(string $path): array
{
    $json = file_get_contents($path);
    Assert::assertIsString($json);
    $result = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    Assert::assertIsArray($result);

    return $result;
}

/**
 * @return array<string,string>
 * @throws \RuntimeException
 */
function dblayerReleasePostgresEnvironment(): array
{
    $config = dblayerRequireDriver('pgsql');
    Assert::assertIsString($config['host']);
    Assert::assertIsInt($config['port']);
    Assert::assertIsString($config['database']);
    Assert::assertIsString($config['username']);
    Assert::assertIsString($config['password']);

    return [
        'DBLAYER_PERF_HOST' => $config['host'],
        'DBLAYER_PERF_PORT' => (string) $config['port'],
        'DBLAYER_PERF_DATABASE' => $config['database'],
        'DBLAYER_PERF_USER' => $config['username'],
        'DBLAYER_PERF_PASSWORD' => $config['password'],
    ];
}

/**
 * Validate configuration keys without normalizing or dropping invalid values.
 *
 * @param array<array-key,mixed> $config
 * @return array<string,mixed>
 */
function dblayerStringKeyedConfig(array $config): array
{
    $result = [];
    foreach ($config as $key => $value) {
        Assert::assertIsString($key);
        $result[$key] = $value;
    }

    return $result;
}

/** Require a real numeric database result before normalizing driver-specific types. */
function dblayerTestInt(mixed $value): int
{
    Assert::assertIsNumeric($value);

    return (int) $value;
}

/**
 * Assert actual runtime types at public API boundaries, including magic dispatch.
 * Keep the runtime contract check independent of the caller's static inference.
 * @param class-string|'array'|'string' $type
 */
function dblayerAssertRuntimeType(mixed $value, string $type): void
{
    match ($type) {
        'array' => Assert::assertIsArray($value),
        'string' => Assert::assertIsString($value),
        default => Assert::assertInstanceOf($type, $value),
    };
}

/** Require the native process wait status without coercing invalid values. */
function dblayerRequireWaitStatus(mixed $status): int
{
    Assert::assertIsInt($status);

    return $status;
}

/** Remove only a test-owned path; never traverse directory symlinks. */
function dblayerRemoveTestPath(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);

        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO) as $entry) {
        Assert::assertInstanceOf(SplFileInfo::class, $entry);
        dblayerRemoveTestPath($entry->getPathname());
    }
    rmdir($path);
}

/** @return array<string,array<string,mixed>> */
function dblayerTestConnections(): array
{
    /** @var array<string,array<string,mixed>>|null $connections */
    static $connections = null;
    if (is_array($connections)) {
        return $connections;
    }
    $connections = ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:']];
    foreach ([
        'mysql' => dblayerMysqlConfigFromEnv(),
        'mariadb' => dblayerMariaDbConfigFromEnv(),
        'pgsql' => dblayerPgsqlConfigFromEnv(),
        'mssql' => dblayerMsSqlConfigFromEnv(),
    ] as $name => $config) {
        if ($config !== null && dblayerCanConnect($config)) {
            $connections[$name] = $config;
        }
    }

    return $connections;
}

/** @return list<string> */ function dblayerAvailableDrivers(): array
{
    return array_keys(dblayerTestConnections());
}
/**
 * @param array<string,mixed> $overrides
 * @return array<string,mixed>
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \RuntimeException
 * @throws \InvalidArgumentException
 */
function dblayerAddConnectionForDriver(string $driver, string $name = 'default', array $overrides = []): array
{
    $config = dblayerStringKeyedConfig(array_replace_recursive(dblayerRequireDriver($driver), $overrides));
    DB::addConnection($config, $name);
    if ($name === 'default') {
        DB::setDefaultConnection($name);
    }

    return $config;
}
function dblayerAutoIncrementPrimaryKey(string $driver, string $column = 'id'): string
{
    return match ($driver) {
        'mysql', 'mariadb' => "{$column} bigint unsigned not null auto_increment primary key", 'pgsql' => "{$column} bigserial primary key", 'mssql' => "{$column} bigint identity(1,1) primary key", default => "{$column} integer primary key autoincrement",
    };
}
function dblayerStringType(string $driver, int $length = 255): string
{
    return match ($driver) {
        'mysql', 'mariadb', 'pgsql' => "varchar({$length})", 'mssql' => "nvarchar({$length})", default => 'text',
    };
}
function dblayerDateTimeType(string $driver): string
{
    return match ($driver) {
        'mysql', 'mariadb' => 'datetime', 'pgsql' => 'timestamp', 'mssql' => 'datetime2', default => 'text',
    };
}
function dblayerTransientDeadlockMessage(string $driver): string
{
    return match ($driver) {
        'mysql' => 'deadlock found when trying to get lock', 'mariadb' => 'deadlock', 'pgsql' => 'deadlock detected', 'mssql' => 'transaction was deadlocked on lock resources and has been chosen as the deadlock victim', default => 'database is locked',
    };
}
/**
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 */
function dblayerConnectionDriver(?string $connection = null): string
{
    return DB::connection($connection)->getDriverName();
}
function dblayerTable(string $prefix): string
{
    return strtolower($prefix . '_' . bin2hex(random_bytes(4)));
}
/**
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \Infocyph\DBLayer\Exceptions\SecurityException
 * @throws \Throwable
 */
function dblayerDropTable(string $table, ?string $connection = null): void
{
    DB::statement(sprintf('drop table if exists %s', $table), [], $connection);
}
/** @return array<string,mixed>|null */ function dblayerConnectionConfig(string $driver): ?array
{
    return dblayerTestConnections()[$driver] ?? null;
}
/**
 * @return array<string,mixed>
 * @throws \RuntimeException
 */
function dblayerRequireDriver(string $driver): array
{
    $config = dblayerConnectionConfig($driver);
    if ($config === null) {
        DB::purge();

        throw new RuntimeException(sprintf(
            'Required driver [%s] is unavailable; CI must provision its extension and service.',
            $driver,
        ));
    }

    return $config;
}

/** @return array<string,mixed>|null */
function dblayerMysqlConfigFromEnv(): ?array
{
    $dsn = dblayerDsnOptions(dblayerEnvFirst(['IC_MYSQL_DSN']));
    $host = dblayerEnvFirst(['DBLAYER_MYSQL_HOST', 'MYSQL_HOST']) ?? ($dsn['host'] ?? null);
    $database = dblayerEnvFirst(['DBLAYER_MYSQL_DATABASE', 'IC_SERVICE_DATABASE', 'MYSQL_DATABASE']) ?? ($dsn['dbname'] ?? null);
    $username = dblayerEnvFirst(['DBLAYER_MYSQL_USERNAME', 'IC_MYSQL_USER', 'IC_SERVICE_USERNAME', 'MYSQL_USERNAME', 'MYSQL_USER']);
    $password = dblayerEnvFirst(['DBLAYER_MYSQL_PASSWORD', 'IC_MYSQL_PASSWORD', 'IC_SERVICE_PASSWORD', 'MYSQL_PASSWORD']) ?? '';
    if ($host === null || $database === null || $username === null) {
        return null;
    }

    return ['driver' => 'mysql', 'host' => $host, 'port' => (int) (dblayerEnvFirst(['DBLAYER_MYSQL_PORT', 'MYSQL_PORT']) ?? ($dsn['port'] ?? '3306')), 'database' => $database, 'username' => $username, 'password' => $password, 'options' => [PDO::ATTR_TIMEOUT => 1]];
}
/** @return array<string,mixed>|null */
function dblayerMariaDbConfigFromEnv(): ?array
{
    $dsn = dblayerDsnOptions(dblayerEnvFirst(['IC_MARIADB_DSN']));
    $host = dblayerEnvFirst(['DBLAYER_MARIADB_HOST', 'MARIADB_HOST']) ?? ($dsn['host'] ?? null);
    $database = dblayerEnvFirst(['DBLAYER_MARIADB_DATABASE', 'IC_SERVICE_DATABASE', 'MARIADB_DATABASE']) ?? ($dsn['dbname'] ?? null);
    $username = dblayerEnvFirst(['DBLAYER_MARIADB_USERNAME', 'IC_MARIADB_USER', 'IC_SERVICE_USERNAME', 'MARIADB_USERNAME', 'MARIADB_USER']);
    $password = dblayerEnvFirst(['DBLAYER_MARIADB_PASSWORD', 'IC_MARIADB_PASSWORD', 'IC_SERVICE_PASSWORD', 'MARIADB_PASSWORD']) ?? '';
    if ($host === null || $database === null || $username === null) {
        return null;
    }

    return ['driver' => 'mariadb', 'host' => $host, 'port' => (int) (dblayerEnvFirst(['DBLAYER_MARIADB_PORT', 'MARIADB_PORT']) ?? ($dsn['port'] ?? '3306')), 'database' => $database, 'username' => $username, 'password' => $password, 'options' => [PDO::ATTR_TIMEOUT => 1]];
}
/** @return array<string,mixed>|null */
function dblayerPgsqlConfigFromEnv(): ?array
{
    $dsn = dblayerDsnOptions(dblayerEnvFirst(['IC_POSTGRES_DSN']));
    $host = dblayerEnvFirst(['DBLAYER_PGSQL_HOST', 'PGSQL_HOST', 'POSTGRES_HOST']) ?? ($dsn['host'] ?? null);
    $database = dblayerEnvFirst(['DBLAYER_PGSQL_DATABASE', 'IC_SERVICE_DATABASE', 'PGSQL_DATABASE', 'POSTGRES_DB']) ?? ($dsn['dbname'] ?? null);
    $username = dblayerEnvFirst(['DBLAYER_PGSQL_USERNAME', 'IC_POSTGRES_USER', 'IC_SERVICE_USERNAME', 'PGSQL_USERNAME', 'POSTGRES_USER']);
    $password = dblayerEnvFirst(['DBLAYER_PGSQL_PASSWORD', 'IC_POSTGRES_PASSWORD', 'IC_SERVICE_PASSWORD', 'PGSQL_PASSWORD', 'POSTGRES_PASSWORD']) ?? '';
    if ($host === null || $database === null || $username === null) {
        return null;
    }

    return ['driver' => 'pgsql', 'host' => $host, 'port' => (int) (dblayerEnvFirst(['DBLAYER_PGSQL_PORT', 'PGSQL_PORT', 'POSTGRES_PORT']) ?? ($dsn['port'] ?? '5432')), 'database' => $database, 'username' => $username, 'password' => $password, 'options' => [PDO::ATTR_TIMEOUT => 1]];
}
/** @return array<string,mixed>|null */
function dblayerMsSqlConfigFromEnv(): ?array
{
    $dsn = dblayerDsnOptions(dblayerEnvFirst(['IC_MSSQL_DSN']));
    [$dsnHost, $dsnPort] = dblayerMsSqlServer($dsn['server'] ?? null);
    $host = dblayerEnvFirst(['DBLAYER_MSSQL_HOST', 'MSSQL_HOST']) ?? $dsnHost;
    $database = dblayerEnvFirst(['DBLAYER_MSSQL_DATABASE', 'IC_SERVICE_DATABASE', 'MSSQL_DATABASE']) ?? ($dsn['database'] ?? null);
    $username = dblayerEnvFirst(['DBLAYER_MSSQL_USERNAME', 'IC_MSSQL_USER', 'IC_SERVICE_USERNAME', 'MSSQL_USERNAME', 'MSSQL_USER']);
    $password = dblayerEnvFirst(['DBLAYER_MSSQL_PASSWORD', 'IC_MSSQL_PASSWORD', 'IC_SERVICE_PASSWORD', 'MSSQL_PASSWORD']) ?? '';
    if ($host === null || $database === null || $username === null) {
        return null;
    }

    return ['driver' => 'mssql', 'host' => $host, 'port' => (int) (dblayerEnvFirst(['DBLAYER_MSSQL_PORT', 'MSSQL_PORT']) ?? $dsnPort ?? '1433'), 'database' => $database, 'username' => $username, 'password' => $password, 'timeout' => 1, 'encrypt' => filter_var(dblayerEnvFirst(['DBLAYER_MSSQL_ENCRYPT']) ?? ($dsn['encrypt'] ?? 'true'), FILTER_VALIDATE_BOOL), 'trust_server_certificate' => filter_var(dblayerEnvFirst(['DBLAYER_MSSQL_TRUST_SERVER_CERTIFICATE']) ?? ($dsn['trustservercertificate'] ?? 'false'), FILTER_VALIDATE_BOOL)];
}

/** @return array<string,string> */
function dblayerDsnOptions(?string $dsn): array
{
    if ($dsn === null) {
        return [];
    }

    $separator = strpos($dsn, ':');
    if ($separator === false) {
        return [];
    }

    $settings = substr($dsn, $separator + 1);
    $options = [];
    foreach (explode(';', $settings) as $setting) {
        $separator = strpos($setting, '=');
        if ($separator === false) {
            continue;
        }

        $key = strtolower(trim(substr($setting, 0, $separator)));
        $value = trim(substr($setting, $separator + 1));
        if ($key !== '' && $value !== '') {
            $options[$key] = $value;
        }
    }

    return $options;
}

/** @return array{0:?string,1:?string} */
function dblayerMsSqlServer(?string $server): array
{
    if ($server === null || $server === '') {
        return [null, null];
    }

    $server = preg_replace('/\Atcp:/i', '', $server) ?? $server;
    $separator = strpos($server, ',');
    if ($separator === false) {
        return [$server, null];
    }

    return [trim(substr($server, 0, $separator)), trim(substr($server, $separator + 1))];
}

/**
 * @return array<string,array{primary:array<string,mixed>,replica:array<string,mixed>}>
 * @throws \RuntimeException
 */
function dblayerReplicationConnections(): array
{
    $connections = [];
    foreach ([
        'mysql' => ['IC_MYSQL_PRIMARY_DSN', 'IC_MYSQL_REPLICA_DSN'],
        'mariadb' => ['IC_MARIADB_PRIMARY_DSN', 'IC_MARIADB_REPLICA_DSN'],
        'pgsql' => ['IC_POSTGRES_PRIMARY_DSN', 'IC_POSTGRES_REPLICA_DSN'],
        'mssql' => ['IC_MSSQL_PRIMARY_DSN', 'IC_MSSQL_REPLICA_DSN'],
    ] as $driver => [$primaryVariable, $replicaVariable]) {
        $primaryDsn = dblayerEnvFirst([$primaryVariable]);
        $replicaDsn = dblayerEnvFirst([$replicaVariable]);
        if ($primaryDsn === null && $replicaDsn === null) {
            continue;
        }
        if ($primaryDsn === null || $replicaDsn === null) {
            throw new RuntimeException(sprintf(
                'Physical replication testing for [%s] requires both %s and %s.',
                $driver,
                $primaryVariable,
                $replicaVariable,
            ));
        }

        $base = dblayerConnectionConfig($driver);
        if ($base === null) {
            throw new RuntimeException(sprintf(
                'Physical replication testing for [%s] cannot connect to its configured primary service.',
                $driver,
            ));
        }

        $primaryConfig = dblayerReplicationEndpoint($base, $driver, $primaryDsn, false);
        $replicaConfig = dblayerReplicationEndpoint($base, $driver, $replicaDsn, true);

        if (!dblayerCanConnect($primaryConfig) || !dblayerCanConnect($replicaConfig)) {
            throw new RuntimeException(sprintf(
                'Physical replication testing for [%s] cannot connect to both configured endpoints.',
                $driver,
            ));
        }

        $connections[$driver] = [
            'primary' => $primaryConfig,
            'replica' => $replicaConfig,
        ];
    }

    return $connections;
}

/**
 * @param array<string,mixed> $base
 * @return array<string,mixed>
 */
function dblayerReplicationEndpoint(array $base, string $driver, string $dsn, bool $replica): array
{
    $options = dblayerDsnOptions($dsn);
    if ($driver === 'mssql') {
        [$host, $port] = dblayerMsSqlServer($options['server'] ?? null);
        $config = array_replace($base, [
            'host' => $host,
            'port' => (int) ($port ?? 0),
            'database' => $options['database'] ?? null,
        ]);
        if ($replica) {
            $config['application_intent'] = 'ReadOnly';
        }

        return $config;
    }

    return array_replace($base, [
        'host' => $options['host'] ?? null,
        'port' => (int) ($options['port'] ?? 0),
        'database' => $options['dbname'] ?? null,
    ]);
}

/** @param array<string,mixed> $config */
function dblayerCanConnect(array $config): bool
{
    $driver = $config['driver'] ?? '';
    if (!is_string($driver)) {
        return false;
    }
    if ($driver === 'sqlite') {
        return true;
    }

    try {
        ConnectionConfig::fromArray($config);
    } catch (Throwable) {
        return false;
    }

    $host = $config['host'] ?? null;
    $database = $config['database'] ?? null;
    $username = $config['username'] ?? '';
    $password = $config['password'] ?? '';
    $port = $config['port'] ?? match ($driver) {
        'pgsql' => 5432,
        'mssql' => 1433,
        default => 3306,
    };
    if (!is_string($host) || !is_string($database) || !is_string($username) || !is_string($password) || !is_int($port)) {
        return false;
    }

    try {
        return dblayerProbePdo($driver, $host, $port, $database, $username, $password, $config);
    } catch (Throwable) {
        return false;
    }
}

/** @param array<string,mixed> $config */
function dblayerProbePdo(string $driver, string $host, int $port, string $database, string $username, string $password, array $config): bool
{
    if (in_array($driver, ['mysql', 'mariadb'], true)) {
        $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $database), $username, $password, [PDO::ATTR_TIMEOUT => 1, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->query('select 1');

        return true;
    }
    if ($driver === 'pgsql') {
        $pdo = new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s;connect_timeout=1', $host, $port, $database), $username, $password, [PDO::ATTR_TIMEOUT => 1, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->query('select 1');

        return true;
    }
    if ($driver === 'mssql') {
        if (!in_array('sqlsrv', PDO::getAvailableDrivers(), true)) {
            return false;
        }
        $dsn = sprintf('sqlsrv:Server=%s,%d;Database=%s;Encrypt=%s;TrustServerCertificate=%s;LoginTimeout=1', $host, $port, $database, !empty($config['encrypt']) ? 'yes' : 'no', !empty($config['trust_server_certificate']) ? 'yes' : 'no');
        $pdo = new PDO($dsn, $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->query('select 1');

        return true;
    }

    return false;
}
/** @param list<string> $keys */
function dblayerEnvFirst(array $keys): ?string
{
    foreach ($keys as $key) {
        $value = getenv($key);
        if ($value !== false && trim($value) !== '') {
            return trim($value);
        }
    }

    return null;
}

dataset('dblayer_drivers', static fn(): array => dblayerAvailableDrivers());
