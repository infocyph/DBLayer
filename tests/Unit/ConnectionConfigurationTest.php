<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Driver\Contracts\DriverInterface;
use Infocyph\DBLayer\Driver\Contracts\QueryCompilerInterface;
use Infocyph\DBLayer\Driver\MySQL\MySQLDriver;
use Infocyph\DBLayer\Driver\PostgreSQL\PostgreSQLDriver;
use Infocyph\DBLayer\Driver\SQLite\SQLiteDriver;
use Infocyph\DBLayer\Driver\SQLServer\SQLServerDriver;
use Infocyph\DBLayer\Driver\Support\Capabilities;
use Infocyph\DBLayer\Driver\Support\DriverRegistry;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Pdo\Mysql;
use PHPUnit\Framework\Assert;

it('applies defaults owned by each concrete driver', function (): void {
    $mysql = ConnectionConfig::fromArray([
        'driver' => 'mysql',
        'database' => 'app',
        'username' => 'app',
    ])->toArray();
    $pgsql = ConnectionConfig::fromArray([
        'driver' => 'pgsql',
        'database' => 'app',
        'username' => 'app',
    ])->toArray();
    $sqlite = ConnectionConfig::fromArray([
        'driver' => 'sqlite',
    ])->toArray();

    expect($mysql)->toMatchArray([
        'host' => '127.0.0.1',
        'port' => 3306,
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
    ])->and($pgsql)->toMatchArray([
        'host' => '127.0.0.1',
        'port' => 5432,
        'charset' => 'utf8',
        'schema' => 'public',
    ])->and($sqlite['database'])->toBe(':memory:')
        ->and($sqlite)->not->toHaveKeys([
            'host',
            'port',
            'username',
            'password',
            'charset',
            'collation',
            'schema',
            'read_session_read_only',
        ]);
});

it('rejects invalid SQLite native transaction mode configuration', function (): void {
    expect(fn(): ConnectionConfig => ConnectionConfig::fromArray(['driver' => 'sqlite', 'transaction_mode' => 'row']))
        ->toThrow(ConnectionException::class, 'must be deferred, immediate or exclusive')
        ->and(fn(): ConnectionConfig => ConnectionConfig::fromArray(['driver' => 'sqlite', 'transaction_mode' => null]))
        ->toThrow(ConnectionException::class, 'must be deferred, immediate or exclusive');
    expect(ConnectionConfig::fromArray(['driver' => 'sqlite', 'transaction_mode' => 'deferred'])->get('transaction_mode'))->toBe('deferred');
});

it('rejects SQLite transaction mode configuration on network drivers', function (string $driver): void {
    expect(fn(): ConnectionConfig => ConnectionConfig::fromArray([
        'driver' => $driver,
        'database' => 'app',
        'username' => 'app',
        'transaction_mode' => 'immediate',
    ]))->toThrow(ConnectionException::class, "Config key 'transaction_mode' is not supported");
})->with(['mysql', 'mariadb', 'pgsql', 'mssql']);

it('rejects built-in options that do not apply to the selected driver', function (
    array $config,
    string $message,
): void {
    expect(static fn(): ConnectionConfig => ConnectionConfig::fromArray(dblayerStringKeyedConfig($config)))
        ->toThrow(ConnectionException::class, $message);
})->with([
    'mysql schema' => [[
        'driver' => 'mysql',
        'database' => 'app',
        'username' => 'app',
        'schema' => 'public',
    ], "Config key 'schema' is not supported by driver 'mysql'."],
    'mysql PostgreSQL SSL mode' => [[
        'driver' => 'mysql',
        'database' => 'app',
        'username' => 'app',
        'sslmode' => 'require',
    ], "Config key 'sslmode' is not supported by driver 'mysql'."],
    'PostgreSQL collation' => [[
        'driver' => 'pgsql',
        'database' => 'app',
        'username' => 'app',
        'collation' => 'utf8mb4_unicode_ci',
    ], "Config key 'collation' is not supported by driver 'pgsql'."],
    'PostgreSQL MySQL CA path' => [[
        'driver' => 'pgsql',
        'database' => 'app',
        'username' => 'app',
        'ssl_ca' => '/run/secrets/ca.pem',
    ], "Config key 'ssl_ca' is not supported by driver 'pgsql'."],
    'SQLite charset' => [[
        'driver' => 'sqlite',
        'database' => ':memory:',
        'charset' => 'utf8',
    ], "Config key 'charset' is not supported by driver 'sqlite'."],
    'SQLite network host' => [[
        'driver' => 'sqlite',
        'database' => ':memory:',
        'host' => '127.0.0.1',
    ], "Config key 'host' is not supported by driver 'sqlite'."],
    'SQLite credentials' => [[
        'driver' => 'sqlite',
        'database' => ':memory:',
        'username' => 'unused',
    ], "Config key 'username' is not supported by driver 'sqlite'."],
    'SQLite TLS policy' => [[
        'driver' => 'sqlite',
        'database' => ':memory:',
        'security' => [
            'require_tls' => true,
        ],
    ], "Security config key 'require_tls' is not supported by driver 'sqlite'."],
]);

it('keeps the DBLayer 4.0 custom driver interface backward compatible', function (): void {
    $legacyDriver = new class implements DriverInterface {
        private SQLiteDriver $driver;

        public function __construct()
        {
            $this->driver = new SQLiteDriver();
        }

        #[\Override]
        public function applyReadOnlyTransaction(\PDO $pdo): void
        {
            $this->driver->applyReadOnlyTransaction($pdo);
        }

        #[\Override]
        public function applyStatementTimeout(\PDO $pdo, int $timeoutMs): void
        {
            $this->driver->applyStatementTimeout($pdo, $timeoutMs);
        }

        /**
         * @throws \Infocyph\DBLayer\Exceptions\QueryException
         */
        #[\Override]
        public function compileExplain(
            string $sql,
            bool $analyze = false,
            bool $buffers = false,
            bool $verbose = false,
            ?string $serverVersion = null,
        ): string {
            return $this->driver->compileExplain($sql, $analyze, $buffers, $verbose, $serverVersion);
        }

        /**
         * @throws \LogicException
         */
        #[\Override]
        public function createCompiler(): QueryCompilerInterface
        {
            return $this->driver->createCompiler();
        }

        #[\Override]
        public function createPdo(ConnectionConfig $config, bool $readOnly = false): \PDO
        {
            return $this->driver->createPdo($config, $readOnly);
        }

        #[\Override]
        public function dateFormat(): string
        {
            return $this->driver->dateFormat();
        }

        #[\Override]
        public function getCapabilities(): Capabilities
        {
            return $this->driver->getCapabilities();
        }

        #[\Override]
        public function getName(): string
        {
            return 'legacy_4_0';
        }

        /**
         * @throws \LogicException
         */
        #[\Override]
        public function maxBindParameters(): int
        {
            return $this->driver->maxBindParameters();
        }

        /**
         * @throws LogicException
         */
        #[\Override]
        public function mergeDefaults(array $config): array
        {
            return $this->driver->mergeDefaults($config);
        }

        /**
         * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
         * @throws \LogicException
         */
        #[\Override]
        public function validateConfig(array $config): void
        {
            $this->driver->validateConfig($config);
        }
    };
    $driverClass = $legacyDriver::class;

    DriverRegistry::register('legacy_4_0', $driverClass);
    DB::addConnection([
        'driver' => 'legacy_4_0',
        'database' => ':memory:',
    ], 'legacy_4_0');

    DB::transaction(static function (Connection $connection): void {
        $connection->statement('create table legacy_rows (id integer primary key)');
        $connection->statement('insert into legacy_rows (id) values (1)');
    }, connection: 'legacy_4_0');

    expect((new ReflectionClass(DriverInterface::class))->hasMethod('beginTransaction'))->toBeFalse()
        ->and(DB::scalar('select count(*) from legacy_rows', [], 'legacy_4_0'))->toBe(1);
});

it('builds an effective PostgreSQL DSN for every accepted connection option', function (): void {
    $config = ConnectionConfig::fromArray([
        'driver' => 'pgsql',
        'host' => 'db.internal',
        'port' => 5433,
        'database' => 'billing',
        'username' => 'app',
        'charset' => 'UTF8',
        'schema' => 'tenant_42',
        'timeout' => 7,
        'sslmode' => 'verify-full',
    ]);

    $method = new ReflectionMethod(PostgreSQLDriver::class, 'buildDsn');
    $dsn = $method->invoke(new PostgreSQLDriver(), $config->toArray(), false);

    expect($dsn)->toBe(
        'pgsql:host=db.internal;port=5433;dbname=billing'
        . ';connect_timeout=7;client_encoding=UTF8'
        . ";options='-csearch_path=tenant_42';sslmode=verify-full",
    );
});

it('builds SQL Server DSNs with explicit transport and routing policy', function (): void {
    $config = ConnectionConfig::fromArray([
        'driver' => 'mssql',
        'host' => 'sql.internal',
        'port' => 1444,
        'database' => 'billing',
        'username' => 'app',
        'timeout' => 7,
        'encrypt' => true,
        'trust_server_certificate' => false,
        'application_intent' => 'ReadWrite',
        'security' => [
            'require_tls' => true,
        ],
    ]);

    $method = new ReflectionMethod(SQLServerDriver::class, 'buildDsn');
    $driver = new SQLServerDriver();

    expect($method->invoke($driver, $config->toArray(), false))->toBe(
        'sqlsrv:Server=sql.internal,1444;Database=billing;Encrypt=yes;TrustServerCertificate=no;ApplicationIntent=ReadWrite;LoginTimeout=7',
    )->and($method->invoke($driver, $config->toArray(), true))->toContain(
        'ApplicationIntent=ReadOnly',
    );
});

it('enables native SQL Server numeric result types when the driver supports them', function (): void {
    $method = new ReflectionMethod(SQLServerDriver::class, 'defaultPdoOptions');
    $options = $method->invoke(new SQLServerDriver(), []);
    Assert::assertIsArray($options);

    expect($options[PDO::ATTR_STRINGIFY_FETCHES] ?? null)->toBeFalse();

    if (defined('PDO::SQLSRV_ATTR_FETCHES_NUMERIC_TYPE')) {
        expect($options[constant('PDO::SQLSRV_ATTR_FETCHES_NUMERIC_TYPE')] ?? null)->toBeTrue();
    }
});

it('enforces SQL Server TLS and application-intent configuration', function (array $override): void {
    expect(static fn(): ConnectionConfig => ConnectionConfig::fromArray(dblayerStringKeyedConfig(array_replace_recursive([
        'driver' => 'mssql',
        'database' => 'app',
        'username' => 'app',
    ], $override))))->toThrow(ConnectionException::class);
})->with([
    'unencrypted required transport' => [[
        'encrypt' => false,
        'security' => ['require_tls' => true],
    ]],
    'unknown application intent' => [[
        'application_intent' => 'NearestReplica',
    ]],
]);

it('validates PostgreSQL DSN tokens before interpolation', function (
    string $key,
    string $value,
): void {
    expect(static fn(): ConnectionConfig => ConnectionConfig::fromArray([
        'driver' => 'pgsql',
        'database' => 'app',
        'username' => 'app',
        $key => $value,
    ]))->toThrow(ConnectionException::class);
})->with([
    'schema injection' => ['schema', "public';-cstatement_timeout=0"],
    'charset injection' => ['charset', 'UTF8;sslmode=disable'],
    'unknown SSL mode' => ['sslmode', 'opportunistic'],
]);

it('maps MySQL collation and TLS settings to constructor-only PDO attributes', function (): void {
    expect(class_exists(Mysql::class))
        ->toBeTrue('pdo_mysql must be installed for the release test matrix.');

    $config = ConnectionConfig::fromArray([
        'driver' => 'mysql',
        'database' => 'app',
        'username' => 'app',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_0900_ai_ci',
        'ssl_ca' => '/run/secrets/mysql-ca.pem',
        'ssl_cert' => '/run/secrets/mysql-client.pem',
        'ssl_key' => '/run/secrets/mysql-client-key.pem',
        'ssl_verify_server_cert' => true,
        'security' => [
            'require_tls' => true,
        ],
    ]);

    $method = new ReflectionMethod(MySQLDriver::class, 'defaultPdoOptions');
    $options = $method->invoke(new MySQLDriver(), $config->toArray());
    Assert::assertIsArray($options);

    expect($options[Mysql::ATTR_INIT_COMMAND] ?? null)
        ->toBe('SET NAMES utf8mb4 COLLATE utf8mb4_0900_ai_ci')
        ->and($options[Mysql::ATTR_SSL_CA] ?? null)->toBe('/run/secrets/mysql-ca.pem')
        ->and($options[Mysql::ATTR_SSL_CERT] ?? null)->toBe('/run/secrets/mysql-client.pem')
        ->and($options[Mysql::ATTR_SSL_KEY] ?? null)->toBe('/run/secrets/mysql-client-key.pem')
        ->and($options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT] ?? null)->toBeTrue();
});

it('accepts only null or sufficiently long cursor signing keys', function (): void {
    $signingKey = random_bytes(32);
    $config = ConnectionConfig::fromArray([
        'driver' => 'sqlite',
        'security' => [
            'cursor_signing_key' => $signingKey,
        ],
    ]);

    expect($config->securityConfig()['cursor_signing_key'] ?? null)->toBe($signingKey);

    expect(static fn(): ConnectionConfig => ConnectionConfig::fromArray([
        'driver' => 'sqlite',
        'security' => [
            'cursor_signing_key' => random_bytes(9),
        ],
    ]))->toThrow(ConnectionException::class, 'at least 32 bytes');
});

it('rejects invalid strategies replicas security limits and allowlist regexes', function (array $override): void {
    expect(fn() => new ConnectionConfig(dblayerStringKeyedConfig(array_replace_recursive([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ], $override))))->toThrow(ConnectionException::class);
})->with([
    'unknown read strategy' => [['read_strategy' => 'fastest']],
    'non-positive replica weight' => [['read' => [['database' => ':memory:', 'weight' => 0]]]],
    'malformed replica entry' => [['read' => ['not-a-replica']]],
    'zero maximum parameters' => [['security' => ['max_params' => 0]]],
    'negative maximum binding bytes' => [['security' => ['max_param_bytes' => -1]]],
    'invalid raw allowlist regex' => [[
        'security' => [
            'raw_sql_policy' => 'allowlist',
            'raw_sql_allowlist' => ['/[invalid/'],
        ],
    ]],
]);

it('allows an explicit PostgreSQL server-managed search path without changing transport policy', function (): void {
    $config = [
        'driver' => 'pgsql',
        'host' => 'proxy.internal',
        'database' => 'billing',
        'username' => 'billing',
        'sslmode' => 'verify-full',
    ];
    $method = new ReflectionMethod(PostgreSQLDriver::class, 'buildDsn');
    $driver = new PostgreSQLDriver();
    $default = ConnectionConfig::fromArray($config);
    $proxy = ConnectionConfig::fromArray($config + ['schema_startup' => false]);

    expect($method->invoke($driver, $default->toArray(), false))->toContain("options='-csearch_path=public'")
        ->and($method->invoke($driver, $proxy->toArray(), false))->not->toContain('search_path')
        ->and($method->invoke($driver, $proxy->toArray(), true))->toContain('sslmode=verify-full')
        ->and($proxy->get('schema'))->toBe('public');

    expect(static fn(): ConnectionConfig => ConnectionConfig::fromArray($config + ['schema_startup' => false, 'schema' => 'tenant_42']))
        ->toThrow(ConnectionException::class, 'cannot be disabled with a custom schema')
        ->and(static fn(): ConnectionConfig => ConnectionConfig::fromArray($config + ['schema_startup' => 'false']))
        ->toThrow(ConnectionException::class)
        ->and(static fn(): ConnectionConfig => ConnectionConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:', 'schema_startup' => false]))
        ->toThrow(ConnectionException::class);
});

it('preserves effective security configuration across reads and immutable replacements', function (): void {
    $config = ConnectionConfig::fromArray([
        'driver' => 'sqlite',
        'database' => ':memory:',
        'security' => ['max_params' => 32, 'strict_identifiers' => false],
    ]);
    $snapshot = $config->securityConfig();
    expect($snapshot)->toMatchArray(['enabled' => true, 'max_params' => 32, 'strict_identifiers' => false]);
    $snapshot['max_params'] = 1;
    expect($config->securityConfig()['max_params'] ?? null)->toBe(32);

    $replacement = $config->with('security', ['max_params' => 64]);
    expect($replacement->securityConfig())->toMatchArray(['enabled' => true, 'max_params' => 64, 'strict_identifiers' => true])
        ->and($config->securityConfig()['max_params'] ?? null)->toBe(32);
});

it('reuses normalized replica descriptors and recomputes derived settings on immutable replacement', function (): void {
    $config = ConnectionConfig::fromArray([
        'driver' => 'pgsql',
        'database' => 'app',
        'username' => 'app',
        'read' => ['host' => ['replica-a', 'replica-b'], 'weight' => 2],
        'write' => ['host' => 'writer'],
        'statement_cache_size' => '24',
    ]);
    $read = $config->getReadConfigs();
    expect($read)->toBe([['host' => 'replica-a', 'weight' => 2], ['host' => 'replica-b', 'weight' => 2]])
        ->and($config->getWriteConfigs())->toBe([['host' => 'writer']])
        ->and($config->statementCacheSize())->toBe(24);
    $read[0]['host'] = 'changed';
    expect($config->getReadConfig())->toBe(['host' => 'replica-a', 'weight' => 2]);

    $replacement = $config->with('read', [])->with('statement_cache_size', 0);
    expect($replacement->hasReadConfig())->toBeFalse()
        ->and($replacement->hasWriteConfig())->toBeTrue()
        ->and($replacement->statementCacheSize())->toBe(0)
        ->and($config->hasReadConfig())->toBeTrue()
        ->and($config->statementCacheSize())->toBe(24);
});

it('marks direct signing keys and credential-bearing configuration entry points sensitive', function (): void {
    $boundaries = [
        [\Infocyph\DBLayer\Pagination\CursorCodec::class, 'encode', 4],
        [\Infocyph\DBLayer\Pagination\CursorCodec::class, 'decode', 3],
        [\Infocyph\DBLayer\Security\Security::class, 'validateToken', 0],
        [\Infocyph\DBLayer\Security\Security::class, 'validateToken', 1],
        [ConnectionConfig::class, '__construct', 0],
        [ConnectionConfig::class, 'fromArray', 0],
        [ConnectionConfig::class, 'with', 1],
        [\Infocyph\DBLayer\DB::class, 'addConnection', 0],
    ];
    foreach ($boundaries as [$class, $method, $position]) {
        $parameters = (new ReflectionMethod($class, $method))->getParameters();
        expect($parameters[$position]->getAttributes(SensitiveParameter::class))->toHaveCount(1);
    }
});

it('compares generated security tokens without accepting a mismatched token', function (): void {
    $token = \Infocyph\DBLayer\Security\Security::generateToken();
    expect(\Infocyph\DBLayer\Security\Security::validateToken($token, $token))->toBeTrue()
        ->and(\Infocyph\DBLayer\Security\Security::validateToken($token . '0', $token))->toBeFalse();
});

it('redacts credential-bearing driver configuration and sensitive digest arguments in stack frames', function (): void {
    foreach ([
        MySQLDriver::class,
        \Infocyph\DBLayer\Driver\MariaDB\MariaDBDriver::class,
        PostgreSQLDriver::class,
        SQLServerDriver::class,
        SQLiteDriver::class,
    ] as $driver) {
        foreach (['createPdo', 'mergeDefaults', 'validateConfig', 'buildDsn'] as $method) {
            $parameter = (new ReflectionMethod($driver, $method))->getParameters()[0];
            expect($parameter->getAttributes(SensitiveParameter::class))->toHaveCount(1);
        }
    }
    $parameter = (new ReflectionMethod(\Infocyph\DBLayer\Security\Security::class, 'hashSensitiveData'))->getParameters()[0];
    expect($parameter->getAttributes(SensitiveParameter::class))->toHaveCount(1)
        ->and(\Infocyph\DBLayer\Security\Security::hashSensitiveData('fixture', 'sha3-256'))->toBe(hash('sha3-256', 'fixture'));
});

it('fails closed for ambiguous MySQL-family duplicate diagnostics', function (): void {
    $driver = new \Infocyph\DBLayer\Driver\MySQL\MySQLDriver();
    $target = ['sole' => false, 'keys' => ['uq_token', 'claims.uq_token']];
    foreach ([
        "Duplicate entry 'token' for key 'uq_token'" => true,
        "Duplicate entry 'token' for key 'claims.uq_token'" => true,
        "Duplicate entry 'token' for key 'uq_family'" => false,
        "Duplicate entry 'token' for key 'other.uq_token'" => false,
        "Duplicate entry 'fake' for key 'uq_token' for key 'uq_family'" => false,
        "Duplicate entry 'fake' for key 'uq_token' trailing" => false,
        "Duplicate entry 'token' for key 'uq_token" => false,
        "Duplicate entry 'token' for key 'uq_token'\n" => false,
        "Localized error 'token' for key 'uq_token'" => false,
        "Duplicate entry '" . str_repeat('a', 400) . "' for key 'uq_token'" => false,
    ] as $message => $expected) {
        $failure = new PDOException('native duplicate');
        $failure->errorInfo = ['23000', 1062, $message];
        expect($driver->isStrictClaimDuplicate($failure, $target))->toBe($expected);
    }

    $failure = new PDOException('native failure');
    $failure->errorInfo = ['23000', 1452, "Duplicate entry 'token' for key 'uq_token'"];
    expect($driver->isStrictClaimDuplicate($failure, $target))->toBeFalse()
        ->and($driver->isStrictClaimDuplicate($failure, ['sole' => true, 'keys' => []]))->toBeFalse();
});

it('classifies native claim duplicates using exact structured driver metadata only', function (): void {
    foreach ([
        ['mysql', '23000', 1062, true],
        ['mariadb', '23000', '1062', true],
        ['mssql', '23000', 2601, true],
        ['mssql', '23000', '2627', true],
        ['mysql', '23000', '01062', false],
        ['mssql', '23000', '2601extra', false],
        ['mssql', '23000', 547, false],
        ['mysql', 'HY000', 1062, false],
        ['mysql', 23000, 1062, false],
        ['mysql', '23000', 1062.0, false],
        ['mysql', '23000', null, false],
        ['mssql', '23000', 1062, false],
    ] as [$driver, $state, $code, $expected]) {
        $failure = new PDOException('duplicate entry fixture');
        $failure->errorInfo = [$state, $code, 'Duplicate entry'];
        expect(\Infocyph\DBLayer\Driver\Support\DriverProfile::isNativeUniqueFailure($driver, $failure))->toBe($expected);
    }
});
