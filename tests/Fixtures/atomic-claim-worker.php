<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use PHPUnit\Framework\Assert;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

pcntl_alarm(20);
$directory = $argv[1] ?? '';
$table = $argv[2] ?? '';
$worker = (int) ($argv[3] ?? '-1');

try {
    $encoded = file_get_contents($directory . '/config.json');
    Assert::assertIsString($encoded);
    $config = json_decode($encoded, true, flags: JSON_THROW_ON_ERROR);
    Assert::assertIsArray($config);
    $connection = new Connection(ConnectionConfig::fromArray($config), 'claim-process');
    $connection->getPdo();
    $driver = $connection->getDriverName();
    if (in_array($driver, ['mysql', 'mariadb'], true)) {
        $connection->statement("set session sql_mode = 'STRICT_TRANS_TABLES'");
        $connection->statement('set innodb_lock_wait_timeout = 10');
    } elseif ($driver === 'mssql') {
        $connection->unprepared('set lock_timeout 10000');
    } elseif ($driver === 'pgsql') {
        $connection->statement("set statement_timeout = '10s'");
    }

    new ReleaseHostStartBarrier($directory, 3, 10.0)->awaitRelease($worker);
    $claimed = $connection->table($table)->insertIfAbsent(['id' => 1, 'value' => $worker + 1], ['id']);
    $connection->disconnect();
    if (file_put_contents($directory . '/result-' . $worker, json_encode(['claimed' => $claimed], JSON_THROW_ON_ERROR)) === false) {
        throw new RuntimeException('Unable to publish atomic claim outcome.');
    }
} catch (Throwable $failure) {
    file_put_contents($directory . '/error-' . $worker, $failure::class . ': ' . $failure->getMessage());
    exit(1);
}
exit(0);
