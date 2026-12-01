<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\Exceptions\DBException;
use Infocyph\DBLayer\Exceptions\TransactionException;

/** @throws RuntimeException */
function nativeSqlServerWaitMarker(string $path, int $seconds): void
{
    $deadline = microtime(true) + $seconds;
    do {
        clearstatcache(true, $path);
        if (is_file($path)) {
            return;
        }

        usleep(20_000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException('Native SQL Server fault gate did not reach its expected state.');
}

/** @throws RuntimeException */
function nativeSqlServerMark(string $path): void
{
    if (!touch($path)) {
        throw new RuntimeException('Unable to signal native SQL Server fault gate.');
    }
}

/** @throws Throwable */
function nativeSqlServerLedgerMatches(Connection $reference): bool
{
    return $reference->table('commit_fault_ledger')->count() === 1
        && $reference->table('commit_fault_ledger')->where('id', 1)->value('amount') === 10
        && $reference->table('commit_fault_balances')->where('id', 1)->value('balance') === 90
        && $reference->table('commit_fault_balances')->where('id', 2)->value('balance') === 110;
}

/** @throws Throwable */
function nativeSqlServerObserve(Connection $reference, string $root): void
{
    nativeSqlServerWaitMarker($root . '/response-held', 40);
    $reference->getPdo()->exec('SET LOCK_TIMEOUT 1000');
    $deadline = microtime(true) + 12;
    do {
        try {
            if (nativeSqlServerLedgerMatches($reference)) {
                nativeSqlServerMark($root . '/commit-observed');
                fwrite(STDOUT, "Independent SQL Server observer verified committed ledger and balances\n");

                return;
            }
        } catch (DBException) {
            // A locked ledger is not proof of a committed outcome.
        }

        usleep(20_000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException('SQL Server durable COMMIT was not independently observed.');
}

/** @throws Throwable */
function nativeSqlServerCommitLoss(Connection $reference, Connection $connection, string $root): void
{
    $reference->statement('CREATE TABLE commit_fault_ledger (id integer primary key, amount integer not null)');
    $reference->statement('CREATE TABLE commit_fault_balances (id integer primary key, balance integer not null)');
    $reference->table('commit_fault_balances')->insert([['id' => 1, 'balance' => 100], ['id' => 2, 'balance' => 100]]);

    $encrypted = $connection->scalar('SELECT encrypt_option FROM sys.dm_exec_connections WHERE session_id = @@SPID');
    if (!is_string($encrypted) || strtoupper($encrypted) !== 'TRUE') {
        throw new RuntimeException('SQL Server fault connection is not encrypted.');
    }

    $attempts = 0;
    $effects = 0;
    $failed = false;
    try {
        $connection->transaction(static function (Connection $active) use (&$attempts, &$effects, $root): void {
            ++$attempts;
            $active->table('commit_fault_ledger')->insert(['id' => $attempts, 'amount' => 10]);
            $active->table('commit_fault_balances')->where('id', 1)->update(['balance' => 90]);
            $active->table('commit_fault_balances')->where('id', 2)->update(['balance' => 110]);
            $active->afterCommit(static function () use (&$effects): void {
                ++$effects;
            });
            nativeSqlServerMark($root . '/arm');
            nativeSqlServerWaitMarker($root . '/armed', 10);
        }, 3);
    } catch (TransactionException) {
        $failed = true;
    }

    nativeSqlServerWaitMarker($root . '/ack-dropped', 1);
    if (!$failed || $attempts !== 1 || $effects !== 0 || $connection->isConnected()
        || $connection->transactionLevel() !== 0 || !nativeSqlServerLedgerMatches($reference)) {
        throw new RuntimeException('SQL Server uncertain COMMIT outcome, callback replay or cleanup mismatch.');
    }

    $result = $connection->transaction(static function (Connection $active): bool {
        return nativeSqlServerLedgerMatches($active);
    });
    if ($result !== true || $connection->transactionLevel() !== 0) {
        throw new RuntimeException('SQL Server idempotent reconciliation after reconnect failed.');
    }

    fwrite(STDOUT, "Encrypted SQL Server COMMIT response lost: one durable row, correct balances, no replay or callback, detached and reusable handle\n");
}

$port = getenv('DBLAYER_TEST_COMMIT_PORT');
$root = getenv('DBLAYER_TEST_COMMIT_ROOT');
$password = getenv('DBLAYER_TEST_MSSQL_PASSWORD');
$mode = getenv('DBLAYER_TEST_COMMIT_MODE');
if ($port === false || !ctype_digit($port) || $root === false || $password === false
    || !in_array($mode, ['worker', 'observe'], true)) {
    throw new RuntimeException('Missing native SQL Server fault configuration.');
}
$root = realpath($root);
if ($root === false || !is_dir($root)) {
    throw new RuntimeException('Invalid native SQL Server fault directory.');
}

$config = [
    'driver' => 'mssql',
    'host' => '127.0.0.1',
    'port' => 1433,
    'database' => 'dblayer',
    'username' => 'sa',
    'password' => $password,
    'encrypt' => true,
    'trust_server_certificate' => true,
    'timeout' => 20,
    'security' => ['require_tls' => true],
];
$reference = new Connection(ConnectionConfig::fromArray($config), 'sqlserver-commit-reference');
try {
    if ($mode === 'observe') {
        nativeSqlServerObserve($reference, $root);
    } else {
        $connection = new Connection(ConnectionConfig::fromArray(array_replace($config, ['port' => (int) $port])), 'sqlserver-commit-fault');
        try {
            nativeSqlServerCommitLoss($reference, $connection, $root);
        } finally {
            $connection->disconnect();
        }
    }
} finally {
    $reference->disconnect();
}
