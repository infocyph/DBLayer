<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Tests\Integration;

use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use PDO;

it('rejects a foreign PDO for pinned schema catalog reads', function (): void {
    DB::purge();
    DB::addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $connection = DB::connection();
    $writer = $connection->getPdo();
    $other = new PDO('sqlite::memory:');
    expect($connection->selectSchemaRows('SELECT 1 AS value', [], $writer))->toBe([['value' => 1]])
        ->and(fn(): array => $connection->selectSchemaRows('SELECT 1 AS value', [], $other))->toThrow(ConnectionException::class);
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
