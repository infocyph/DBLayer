<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\Driver\MySQLFamily\AbstractMySqlFamilyDriver;
use Infocyph\DBLayer\Driver\SQLServer\SQLServerDriver;
use Infocyph\DBLayer\Driver\Support\DriverProfile;
use Infocyph\DBLayer\Query\Core\CompiledQuery;
use Infocyph\DBLayer\Query\QueryBuilder;

/** @throws RuntimeException */
function claimCatalogEnv(string $name): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        throw new RuntimeException('Missing native catalog fixture environment: ' . $name);
    }

    return $value;
}

/**
 * @return array<string,mixed>
 * @throws RuntimeException
 */
function claimCatalogConfig(string $backend): array
{
    return match ($backend) {
        'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'pgsql' => [
            'driver' => 'pgsql',
            'host' => claimCatalogEnv('DBLAYER_PERF_HOST'),
            'port' => (int) claimCatalogEnv('DBLAYER_PERF_PORT'),
            'database' => claimCatalogEnv('DBLAYER_PERF_DATABASE'),
            'username' => claimCatalogEnv('DBLAYER_PERF_USER'),
            'password' => claimCatalogEnv('DBLAYER_PERF_PASSWORD'),
        ],
        'mysql', 'mariadb' => [
            'driver' => $backend,
            'host' => '127.0.0.1',
            'port' => 3308,
            'database' => 'dblayer',
            'username' => 'dblayer',
            'password' => 'dblayer',
            'ssl_ca' => claimCatalogEnv('DBLAYER_TEST_TLS_ROOT') . '/ca.crt',
            'ssl_verify_server_cert' => true,
            'security' => ['require_tls' => true],
        ],
        'mssql' => [
            'driver' => 'mssql',
            'host' => '127.0.0.1',
            'port' => 1433,
            'database' => 'dblayer',
            'username' => 'sa',
            'password' => claimCatalogEnv('DBLAYER_TEST_MSSQL_PASSWORD'),
            'encrypt' => true,
            'trust_server_certificate' => true,
        ],
        default => throw new RuntimeException('Unsupported native catalog fixture.'),
    };
}

/** @throws Throwable */
function claimCatalogPreflight(Connection $connection, PDO $pdo, CompiledQuery $compiled, string $table): void
{
    $driver = $connection->getDriver();
    $anyUnique = $compiled->claimTarget === [];
    $eligible = match (true) {
        $driver instanceof AbstractMySqlFamilyDriver => $driver->strictClaimTarget($pdo, $table, array_keys($compiled->claimTarget)) !== null,
        $driver instanceof SQLServerDriver => $anyUnique
            ? $driver->anyClaimTransactionCount($pdo, $table) !== null
            : $driver->conditionalClaimSql($pdo, $table, $compiled->claimTarget, $compiled->sql) !== null,
        default => DriverProfile::isNativeClaimTableEligible($pdo, $connection->getDriverName(), $table, $anyUnique),
    };
    if (!$eligible) {
        throw new RuntimeException('Native catalog rejected the qualification fixture.');
    }
}

/**
 * @param list<float> $samples
 * @return array{median_ms:float,p95_ms:float,min_ms:float,max_ms:float}
 * @throws RuntimeException
 */
function claimCatalogSummary(array $samples): array
{
    if ($samples === []) {
        throw new RuntimeException('Missing measured claim samples.');
    }

    sort($samples, SORT_NUMERIC);
    $count = count($samples);

    return [
        'median_ms' => ($samples[intdiv($count - 1, 2)] + $samples[intdiv($count, 2)]) / 2.0,
        'p95_ms' => $samples[(int) ceil((float) $count * 0.95) - 1],
        'min_ms' => $samples[0],
        'max_ms' => $samples[$count - 1],
    ];
}

/**
 * @param array{id:int,token:string,value:int} $row
 * @param list<string>|null $target
 * @throws Throwable
 */
function claimCatalogInsert(QueryBuilder $query, array $row, ?array $target): bool
{
    return $target === null ? $query->insertIfAbsentAny($row) : $query->insertIfAbsent($row, $target);
}

/**
 * Sample the actual preflight path separately from the complete native claim.
 * This is not a subtraction-based or server-observed round-trip estimate.
 * @return array<string,mixed>
 * @throws Throwable
 */
function claimCatalogMeasure(Connection $connection, string $table, bool $anyUnique = false): array
{
    $pdo = $connection->getPdo();
    $target = $anyUnique ? null : ['token'];
    $compiled = $connection->getCompiler()->compile(
        $connection->table($table)->toInsertPayload(
            [['id' => 1, 'token' => 'shared-token', 'value' => 1]],
            mode: $anyUnique ? 'claim-any' : 'claim',
            uniqueBy: $target ?? [],
        ),
    );
    $catalog = $fresh = $duplicate = [];

    for ($sample = 0; $sample < 120; ++$sample) {
        $started = hrtime(true);
        claimCatalogPreflight($connection, $pdo, $compiled, $table);
        $catalogMs = (float) (hrtime(true) - $started) / 1_000_000.0;

        $freshRow = ['id' => 1, 'token' => 'shared-token', 'value' => 1];
        $started = hrtime(true);
        $inserted = claimCatalogInsert($connection->table($table), $freshRow, $target);
        $freshMs = (float) (hrtime(true) - $started) / 1_000_000.0;

        $duplicateRow = ['id' => 2, 'token' => 'shared-token', 'value' => 2];
        $started = hrtime(true);
        $repeated = claimCatalogInsert($connection->table($table), $duplicateRow, $target);
        $duplicateMs = (float) (hrtime(true) - $started) / 1_000_000.0;

        if (!$inserted || $repeated || $connection->table($table)->where('id', 1)->delete() !== 1) {
            throw new RuntimeException('Native claim qualification outcome mismatch.');
        }

        if ($sample >= 20) {
            $catalog[] = $catalogMs;
            $fresh[] = $freshMs;
            $duplicate[] = $duplicateMs;
        }
    }

    return [
        'samples' => count($catalog),
        'warmup_samples' => 20,
        'catalog_path' => claimCatalogSummary($catalog),
        'complete_fresh_claim' => claimCatalogSummary($fresh),
        'complete_duplicate_claim' => claimCatalogSummary($duplicate),
        'catalog_statement_executions_per_claim_expected_from_source' => $connection->getDriver() instanceof AbstractMySqlFamilyDriver ? 2 : 1,
        'duplicate_transaction_state_statements_expected_from_source' => $anyUnique && $connection->getDriver() instanceof SQLServerDriver && $connection->inTransaction() ? 1 : 0,
        'accounting' => 'Direct native catalog-path latency and separately measured end-to-end claim latency; statement count is source-derived, not network-observed.',
    ];
}

$backend = claimCatalogEnv('DBLAYER_CATALOG_DRIVER');
$connection = new Connection(ConnectionConfig::fromArray(claimCatalogConfig($backend)), 'claim-catalog-qualification');
$table = $backend === 'mssql' ? 'dbo.dblayer_catalog_perf' : 'dblayer_catalog_perf';

try {
    $pdo = $connection->getPdo();
    if (in_array($backend, ['mysql', 'mariadb'], true)) {
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
        $pdo->exec("SET SESSION lc_messages = 'en_US'");
    } elseif ($backend === 'mssql') {
        $pdo->exec('SET XACT_ABORT OFF; SET IMPLICIT_TRANSACTIONS OFF');
    }
    $connection->statement('CREATE TABLE ' . $table . ' (id INTEGER PRIMARY KEY, token VARCHAR(64) NOT NULL UNIQUE, value INTEGER NOT NULL)');

    try {
        $evidence = claimCatalogMeasure($connection, $table);
        $evidence['targetless'] = claimCatalogMeasure($connection, $table, true);
        if ($backend === 'mssql') {
            $connection->transaction(static function (Connection $active) use ($table, &$evidence): void {
                $evidence['targetless_transaction'] = claimCatalogMeasure($active, $table, true);
            });
        }
        $evidence['backend'] = $backend;
        $evidence['php'] = PHP_VERSION;
        $evidence['server'] = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        fwrite(STDOUT, json_encode($evidence, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
    } finally {
        $connection->statement('DROP TABLE ' . $table);
    }
} finally {
    $connection->disconnect();
}
