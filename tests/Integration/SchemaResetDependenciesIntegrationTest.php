<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Tests\Integration;

use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\SchemaManager;
use Infocyph\DBLayer\Schema\SchemaResetDependencies;
use Infocyph\DBLayer\Schema\SchemaResetSession;
use PDO;

it('rejects visible incoming foreign keys before preparing a scoped network reset', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'reset_dependencies');
    $connection = DB::connection('reset_dependencies');
    $schema = new SchemaManager($connection);
    $parent = dblayerTable('reset_dependency_parent');
    $child = dblayerTable('reset_dependency_child');
    $foreign = dblayerTable('reset_dependency_fk');

    try {
        $schema->create($parent, static fn(Blueprint $table) => $table->integer('id')->primary());
        $schema->create($child, static function (Blueprint $table) use ($parent, $foreign): void {
            $table->integer('parent_id');
            $table->foreign('parent_id', $foreign)->references('id')->on($parent);
        });
        $columns = $schema->inspectColumns($parent);
        $namespace = $columns[0]['namespace'];
        expect(fn(): array => SchemaResetDependencies::prepare($connection, ["$namespace.$parent"]))
            ->toThrow(SchemaException::class, 'incoming foreign key');
        $session = SchemaResetSession::capture($connection);
        $preparation = SchemaResetDependencies::prepare($connection, ["$namespace.$parent", "$namespace.$child"], $session->writer());
        expect(fn(): array => SchemaResetDependencies::prepare($connection, ["$namespace.$parent", "$namespace.$child"], new PDO('sqlite::memory:')))
            ->toThrow(ConnectionException::class);
        expect($preparation)->toHaveCount($driver === 'mssql' ? 1 : 0);
        if ($driver === 'mssql') {
            expect($preparation[0])->toContain($child)->toContain($foreign);
        }
        expect($schema->inspectForeignKeyColumns($child))->toHaveCount(1);
    } finally {
        $schema->dropIfExists($child);
        $schema->dropIfExists($parent);
    }
})->with(static fn(): array => array_values(array_intersect(dblayerAvailableDrivers(), ['mysql', 'mariadb', 'mssql'])));

it('rejects a reset during an active transaction even when inventory is empty', function (): void {
    DB::addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $connection = DB::connection();
    $schema = new SchemaManager($connection);
    $connection->begin();
    try {
        expect(fn() => $schema->dropAllTables(true))->toThrow(SchemaException::class)
            ->and($connection->managedTransactionLevel())->toBe(1)
            ->and($schema->tables())->toBe([]);
    } finally {
        $connection->rollbackTransaction();
    }
    $schema->dropAllTables(true);
    expect($schema->tables())->toBe([]);
});

it('keeps PostgreSQL reset inventory and drop targets in one explicit namespace', function (): void {
    dblayerAddConnectionForDriver('pgsql', 'reset_namespace');
    $connection = DB::connection('reset_namespace');
    $schema = new SchemaManager($connection);
    $selected = dblayerTable('reset_selected');
    $outside = dblayerTable('reset_outside');

    try {
        $connection->statement('CREATE SCHEMA ' . $selected);
        $connection->statement('CREATE SCHEMA ' . $outside);
        $schema->create($selected . '.items', static fn(Blueprint $table) => $table->integer('id'));
        $schema->create($outside . '.items', static fn(Blueprint $table) => $table->integer('id'));
        $connection->statement('SET search_path TO ' . $selected . ', ' . $outside);
        expect($schema->tables())->toBe(['items']);
        $schema->dropAllTables(true);
        expect($schema->hasTable($selected . '.items'))->toBeFalse()
            ->and($schema->hasTable($outside . '.items'))->toBeTrue();
    } finally {
        $connection->statement('RESET search_path');
        $connection->statement('DROP SCHEMA IF EXISTS ' . $selected . ' CASCADE');
        $connection->statement('DROP SCHEMA IF EXISTS ' . $outside . ' CASCADE');
    }
});
