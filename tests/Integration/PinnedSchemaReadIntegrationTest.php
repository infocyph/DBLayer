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
