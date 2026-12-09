<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Migration\Seeder;
use Infocyph\DBLayer\Migration\SeedContext;
use Infocyph\DBLayer\Migration\SeedRunner;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \Infocyph\DBLayer\Exceptions\SchemaException
 * @throws \LogicException
 * @throws \Infocyph\DBLayer\Exceptions\SecurityException
 * @throws \Throwable
 */
function seedEdgeConnection(): Connection
{
    DB::purge();
    DB::addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $connection = DB::connection();
    (new SchemaManager($connection))->create('seed_items', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    return $connection;
}

it('executes Seeder objects and generator manifests in order', function (): void {
    $connection = seedEdgeConnection();
    $objectSeeder = new class implements Seeder {
        /**
         * @throws \LogicException
         * @throws \Infocyph\DBLayer\Exceptions\QueryException
         * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
         * @throws \Infocyph\DBLayer\Exceptions\SecurityException
         * @throws \Infocyph\Runwire\Exception\CancelledException
         * @throws \Throwable
         */
        #[\Override]
        public function run(Connection $connection, SeedContext $context): void
        {
            if ($context->connection() !== $connection) {
                throw new LogicException('Seed context connection mismatch.');
            }

            $connection->table('seed_items')->insert(['name' => 'object']);
        }
    };
    $manifest = static function () use ($objectSeeder): Generator {
        yield $objectSeeder;
        yield static fn(Connection $db) => $db->table('seed_items')->insert(['name' => 'callable']);
    };

    $count = (new SeedRunner($connection))->run($manifest());

    expect($count)->toBe(2)
        ->and(array_column($connection->table('seed_items')->orderBy('id')->get(), 'name'))
        ->toBe(['object', 'callable']);
});

it('retains earlier writes when non-transactional seeding fails', function (): void {
    $connection = seedEdgeConnection();

    expect(fn(): int => (new SeedRunner($connection))->run([
        static fn(Connection $db) => $db->table('seed_items')->insert(['name' => 'retained']),
        static fn() => throw new RuntimeException('non-transactional failure'),
    ], false))->toThrow(RuntimeException::class, 'non-transactional failure')
        ->and($connection->table('seed_items')->count())->toBe(1)
        ->and($connection->table('seed_items')->value('name'))->toBe('retained');
});

it('accepts an empty seed manifest', function (): void {
    $connection = seedEdgeConnection();

    expect((new SeedRunner($connection))->run([]))->toBe(0)
        ->and($connection->table('seed_items')->count())->toBe(0);
});

it('rejects invalid seed definitions without executing later entries', function (): void {
    $connection = seedEdgeConnection();

    expect(fn(): int => (new SeedRunner($connection))->run([
        new stdClass(),
        static fn(Connection $db) => $db->table('seed_items')->insert(['name' => 'never']),
    ]))->toThrow(InvalidArgumentException::class, 'Seeder or be callable')
        ->and($connection->table('seed_items')->count())->toBe(0);
});

it('executes nested seeders synchronously in one seed context', function (): void {
    $connection = seedEdgeConnection();
    $parent = new class implements Seeder {
        /**
         * @throws \Infocyph\DBLayer\Exceptions\QueryException
         * @throws \LogicException
         * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
         * @throws \Infocyph\DBLayer\Exceptions\SecurityException
         * @throws \Infocyph\Runwire\Exception\CancelledException
         * @throws \Throwable
         */
        #[\Override]
        public function run(Connection $connection, SeedContext $context): void
        {
            $connection->table('seed_items')->insert(['name' => 'parent-before']);
            $count = $context->call([
                static fn(Connection $db) => $db->table('seed_items')->insert(['name' => 'child']),
            ]);
            if ($count !== 1) {
                throw new LogicException('Nested seeder count mismatch.');
            }

            $connection->table('seed_items')->insert(['name' => 'parent-after']);
        }
    };

    $count = (new SeedRunner($connection))->run([
        $parent,
        static fn(Connection $db) => $db->table('seed_items')->insert(['name' => 'sibling']),
    ]);

    expect($count)->toBe(3)
        ->and(array_column($connection->table('seed_items')->orderBy('id')->get(), 'name'))
        ->toBe(['parent-before', 'child', 'parent-after', 'sibling']);
});

it('rolls back parent and child seed writes together', function (): void {
    $connection = seedEdgeConnection();
    $parent = new class implements Seeder {
        /**
         * @throws \Infocyph\DBLayer\Exceptions\QueryException
         * @throws \LogicException
         * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
         * @throws \Infocyph\DBLayer\Exceptions\SecurityException
         * @throws \Infocyph\Runwire\Exception\CancelledException
         * @throws \Throwable
         */
        #[\Override]
        public function run(Connection $connection, SeedContext $context): void
        {
            $connection->table('seed_items')->insert(['name' => 'parent']);
            $context->call([
                static fn(Connection $db) => $db->table('seed_items')->insert(['name' => 'child']),
                static fn() => throw new RuntimeException('nested seed failure'),
            ]);
        }
    };

    expect(fn(): int => (new SeedRunner($connection))->run([$parent]))
        ->toThrow(RuntimeException::class, 'nested seed failure')
        ->and($connection->table('seed_items')->count())->toBe(0);
});

it('rejects escaped seed contexts after successful or failed execution', function (bool $fails): void {
    $connection = seedEdgeConnection();
    $captured = null;
    $seeder = static function (Connection $db, SeedContext $context) use (&$captured, $fails): void {
        $captured = $context;
        $db->table('seed_items')->insert(['name' => 'parent']);
        if ($fails) {
            throw new RuntimeException('seed failed');
        }
    };
    $runner = new SeedRunner($connection);
    if ($fails) {
        expect(fn() => $runner->run([$seeder]))->toThrow(RuntimeException::class, 'seed failed');
    } else {
        expect($runner->run([$seeder]))->toBe(1);
    }

    \PHPUnit\Framework\Assert::assertInstanceOf(SeedContext::class, $captured);
    expect(fn() => $captured->call([
        static fn(Connection $db) => $db->table('seed_items')->insert(['name' => 'escaped']),
    ]))->toThrow(LogicException::class, 'not active')
        ->and($connection->table('seed_items')->count())->toBe($fails ? 0 : 1);
})->with([true, false]);

it('closes the seed execution context before after-commit callbacks run', function (): void {
    $connection = seedEdgeConnection();
    $blocked = false;
    $count = (new SeedRunner($connection))->run([
        static function (Connection $db, SeedContext $context) use (&$blocked): void {
            $db->table('seed_items')->insert(['name' => 'parent']);
            $db->afterCommit(static function () use ($context, &$blocked): void {
                try {
                    $context->call([
                        static fn(Connection $db) => $db->table('seed_items')->insert(['name' => 'escaped']),
                    ]);
                } catch (LogicException) {
                    $blocked = true;
                }
            });
        },
    ]);

    expect($count)->toBe(1)
        ->and($blocked)->toBeTrue()
        ->and($connection->table('seed_items')->count())->toBe(1);
});
