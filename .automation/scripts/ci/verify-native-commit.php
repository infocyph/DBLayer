<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\Exceptions\TransactionException;

$port = getenv('DBLAYER_TEST_COMMIT_PORT');
if ($port === false || !ctype_digit($port)) {
    throw new RuntimeException('Missing native commit fault proxy port.');
}

$config = [
    'driver' => 'pgsql',
    'host' => '127.0.0.1',
    'port' => 5432,
    'database' => 'dblayer',
    'username' => 'dblayer',
    'password' => 'dblayer',
    'sslmode' => 'disable',
];
$reference = new Connection(ConnectionConfig::fromArray($config), 'commit-reference');
$connection = new Connection(ConnectionConfig::fromArray(array_replace($config, ['port' => (int) $port])), 'commit-fault');
$attempts = 0;
$effects = 0;
$failed = false;

try {
    $reference->statement('CREATE TABLE commit_fault_ledger (id integer primary key, amount integer not null)');
    try {
        $connection->transaction(static function (Connection $active) use (&$attempts, &$effects): void {
            ++$attempts;
            $active->table('commit_fault_ledger')->insert(['id' => $attempts, 'amount' => 42]);
            $active->afterCommit(static function () use (&$effects): void {
                ++$effects;
            });
        }, 3);
    } catch (TransactionException) {
        $failed = true;
    }

    if (!$failed || $attempts !== 1 || $effects !== 0 || $connection->isConnected()
        || $connection->transactionLevel() !== 0
        || $reference->table('commit_fault_ledger')->count() !== 1
        || $reference->table('commit_fault_ledger')->where('id', 1)->value('amount') !== 42) {
        throw new RuntimeException('Uncertain COMMIT durable outcome, callback replay or connection cleanup mismatch.');
    }

    fwrite(STDOUT, "Native COMMIT acknowledgement lost: one durable row, one attempt, no callback, detached handle\n");
} finally {
    $connection->disconnect();
    $reference->disconnect();
}
