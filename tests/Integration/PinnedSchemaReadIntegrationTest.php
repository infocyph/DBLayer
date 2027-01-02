<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Tests\Integration;

use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Events\DatabaseEvents\QueryExecuted;
use Infocyph\DBLayer\Events\Events;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use PDO;
use PHPUnit\Framework\Assert;

it('rejects a foreign PDO for pinned schema catalog reads', function (): void {
    DB::purge();
    DB::addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $connection = DB::connection();
    $writer = $connection->getPdo();
    $other = new PDO('sqlite::memory:');
    expect($connection->selectSchemaRows('SELECT 1 AS value', [], $writer))->toBe([['value' => 1]])
        ->and(fn(): array => $connection->selectSchemaRows('SELECT 1 AS value', [], $other))->toThrow(ConnectionException::class);
});

it('rejects a writer replaced by a pinned schema read observer after execution', function (): void {
    dblayerAddConnectionForDriver('sqlite');
    $connection = DB::connection();
    $writer = $connection->getPdo();
    Events::listen('db.query.executed', static function (QueryExecuted $event) use ($connection): void {
        if ($event->connection === $connection) {
            $connection->disconnect();
        }
    });

    try {
        expect(fn(): array => $connection->selectSchemaRows('SELECT 1 AS value', [], $writer))
            ->toThrow(ConnectionException::class, 'original real writer')
            ->and($connection->isConnected())->toBeFalse();
    } finally {
        Events::forgetAll();
    }
});

it('executes a bound ledger mutation only on its original physical writer', function (): void {
    DB::purge();
    DB::addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $connection = DB::connection();
    $connection->statement('CREATE TABLE pinned_ledger (id INTEGER PRIMARY KEY, batch INTEGER)');
    $writer = $connection->getPdo();
    $query = $connection->getCompiler()->compile($connection->table('pinned_ledger')->toInsertPayload(['id' => 1, 'batch' => -1]));
    expect(fn(): int => $connection->executePinnedLedgerMutation($query, new PDO('sqlite::memory:')))->toThrow(ConnectionException::class)
        ->and($connection->executePinnedLedgerMutation($query, $writer))->toBe(1)
        ->and($connection->selectSchemaRows('SELECT batch FROM pinned_ledger', [], $writer))->toBe([['batch' => -1]])
        ->and(fn(): int => $connection->executePinnedLedgerMutation($query, $writer))->toThrow(ConnectionException::class);
});

it('opens a distinct private MariaDB schema session without replacing the selected writer', function (): void {
    dblayerAddConnectionForDriver('mariadb', 'isolated_schema_writer');
    $connection = DB::connection('isolated_schema_writer');
    $writer = $connection->getPdo();
    $isolated = $connection->openMariaDBSchemaWriter($writer);
    $identity = $isolated->query('SELECT CONNECTION_ID()');
    Assert::assertInstanceOf(\PDOStatement::class, $identity);
    try {
        expect($identity->fetchColumn())->not->toBe($connection->scalar('SELECT CONNECTION_ID()'))
            ->and($isolated->getAttribute(PDO::ATTR_PERSISTENT))->toBeIn([false, 0, '0'])
            ->and($connection->getPdo())->toBe($writer)
            ->and($isolated->inTransaction())->toBeFalse()
            ->and($writer->inTransaction())->toBeFalse();
    } finally {
        $identity->closeCursor();
    }

    expect(fn(): PDO => $connection->openMariaDBSchemaWriter($isolated))->toThrow(ConnectionException::class);
    $connection->begin();
    try {
        expect(fn(): PDO => $connection->openMariaDBSchemaWriter($writer))->toThrow(ConnectionException::class)
            ->and($connection->managedTransactionLevel())->toBe(1);
    } finally {
        $connection->rollbackTransaction();
    }
});
