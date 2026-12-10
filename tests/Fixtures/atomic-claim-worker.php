<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\Support\ArrayNormalizer;
use PHPUnit\Framework\Assert;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

pcntl_alarm(20);
$worker = match ($argv[1] ?? '') {
    '0' => 0,
    '1' => 1,
    '2' => 2,
    default => throw new InvalidArgumentException('Invalid claim worker.'),
};

try {
    $encoded = file_get_contents('config.json');
    Assert::assertIsString($encoded);
    $config = json_decode($encoded, true, flags: JSON_THROW_ON_ERROR);
    Assert::assertIsArray($config);
    $settings = ArrayNormalizer::stringKeyArray($config);
    if (count($settings) !== count($config)) {
        throw new InvalidArgumentException('Expected a named connection setting.');
    }

    $connection = new Connection(ConnectionConfig::fromArray($settings), 'claim-process');
    $connection->getPdo();
    $driver = $connection->getDriverName();
    if (in_array($driver, ['mysql', 'mariadb'], true)) {
        $connection->statement("set session sql_mode = 'STRICT_TRANS_TABLES'");
        $connection->statement("set session lc_messages = 'en_US'");
        $connection->statement('set innodb_lock_wait_timeout = 10');
    } elseif ($driver === 'mssql') {
        $connection->unprepared('set lock_timeout 10000; set xact_abort off; set implicit_transactions off');
    } elseif ($driver === 'pgsql') {
        $connection->statement("set statement_timeout = '10s'");
    }

    new ReleaseHostStartBarrier('.', 3, 10.0)->awaitRelease($worker);
    $claimed = match ($argv[2] ?? 'integer') {
        'integer' => $connection->table('dblayer_process_claim')->insertIfAbsent(['id' => 1, 'value' => $worker + 1], ['id']),
        'text' => $connection->table('dblayer_process_claim')->insertIfAbsent(['id' => $worker + 1, 'token' => 'shared-token', 'value' => $worker + 1], ['token']),
        'any' => $connection->table('dblayer_process_claim')->insertIfAbsentAny(['id' => $worker + 1, 'token' => 'shared-token', 'value' => $worker + 1]),
        default => throw new InvalidArgumentException('Invalid claim worker scenario.'),
    };
    $connection->disconnect();
    if (file_put_contents('result-' . $worker, json_encode(['claimed' => $claimed], JSON_THROW_ON_ERROR)) === false) {
        throw new RuntimeException('Unable to publish atomic claim outcome.');
    }
} catch (Throwable $failure) {
    file_put_contents('error-' . $worker, $failure::class . ': ' . $failure->getMessage());
    ReleaseHostResources::exitForkedWorker(1);
}
