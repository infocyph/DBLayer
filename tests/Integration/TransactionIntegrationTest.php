<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Events\DatabaseEvents\QueryExecuted;
use Infocyph\DBLayer\Events\DatabaseEvents\TransactionBeginning;
use Infocyph\DBLayer\Events\Events;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Exceptions\TransactionException;
use PHPUnit\Framework\Assert;

it('commits successful transactions and rolls back failed ones', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);
    $schemaDriver = dblayerConnectionDriver();
    $table = dblayerTable('payments');

    DB::statement(
        sprintf(
            'create table %s (
            %s,
            ref %s
        )',
            $table,
            dblayerAutoIncrementPrimaryKey($schemaDriver),
            dblayerStringType($schemaDriver),
        ),
    );

    DB::transaction(static function (Connection $connection) use ($table): void {
        $connection->table($table)->insert(['ref' => 'committed']);
    });

    expect(DB::table($table)->count())->toBe(1);

    expect(static function () use ($table): mixed {
        return DB::transaction(static function (Connection $connection) use ($table): void {
            $connection->table($table)->insert(['ref' => 'rolled-back']);

            throw new \RuntimeException('force rollback');
        });
    })->toThrow(TransactionException::class);

    expect(DB::table($table)->count())->toBe(1);
    expect(DB::table($table)->value('ref'))->toBe('committed');
})->with('dblayer_drivers');

it('supports nested transactions with savepoint rollbacks', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);
    $schemaDriver = dblayerConnectionDriver();
    $table = dblayerTable('events');

    DB::statement(
        sprintf(
            'create table %s (
            %s,
            name %s
        )',
            $table,
            dblayerAutoIncrementPrimaryKey($schemaDriver),
            dblayerStringType($schemaDriver),
        ),
    );

    DB::beginTransaction();
    DB::table($table)->insert(['name' => 'outer']);

    DB::beginTransaction();
    DB::table($table)->insert(['name' => 'inner']);
    DB::rollBack();

    DB::commit();

    expect(DB::table($table)->pluck('name'))->toBe(['outer']);
})->with('dblayer_drivers');

it('never commits or rolls back a replacement transaction frame from a callback', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);
    $connection = DB::connection();
    $table = dblayerTable('owned_replacement');
    $connection->statement('CREATE TABLE ' . $table . ' (id INTEGER PRIMARY KEY)');
    $attempts = 0;
    try {
        expect(function () use ($connection, $table, &$attempts): void {
            $connection->transaction(static function (Connection $active) use ($table, &$attempts): void {
                ++$attempts;
                $active->table($table)->insert(['id' => 1]);
                $active->commitTransaction();
                $active->begin();
                $active->table($table)->insert(['id' => 2]);
            }, 3);
        })->toThrow(TransactionException::class, 'owned transaction boundary');
        expect($attempts)->toBe(1)
            ->and($connection->managedTransactionLevel())->toBe(1)
            ->and($connection->table($table)->count())->toBe(2);
        $connection->rollbackTransaction();
        expect($connection->table($table)->pluck('id'))->toBe([1]);
    } finally {
        if ($connection->managedTransactionLevel() > 0) {
            $connection->rollbackTransaction();
        }
        $connection->statement('DROP TABLE ' . $table);
    }
})->with('dblayer_drivers');

it('rejects unbalanced nested callback frames without finalizing either frame', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);
    $connection = DB::connection();
    $table = dblayerTable('owned_unbalanced');
    $connection->statement('CREATE TABLE ' . $table . ' (id INTEGER PRIMARY KEY)');
    try {
        expect(fn(): mixed => $connection->transaction(static function (Connection $active) use ($table): void {
            $active->table($table)->insert(['id' => 1]);
            $active->begin();
            $active->table($table)->insert(['id' => 2]);
        }))->toThrow(TransactionException::class, 'owned transaction boundary');
        expect($connection->managedTransactionLevel())->toBe(2)
            ->and($connection->table($table)->count())->toBe(2);
        $connection->rollbackTransaction();
        expect($connection->managedTransactionLevel())->toBe(1)
            ->and($connection->table($table)->pluck('id'))->toBe([1]);
        $connection->rollbackTransaction();
        expect($connection->table($table)->count())->toBe(0);
    } finally {
        while ($connection->managedTransactionLevel() > 0) {
            $connection->rollbackTransaction();
        }
        $connection->statement('DROP TABLE ' . $table);
    }
})->with('dblayer_drivers');

it('retains the outer frame through balanced nested callback transactions', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);
    $connection = DB::connection();
    expect($connection->transaction(static function (Connection $active): int {
        expect($active->transaction(static fn(): int => 42))->toBe(42)
            ->and($active->managedTransactionLevel())->toBe(1);

        return 42;
    }))->toBe(42)->and($connection->managedTransactionLevel())->toBe(0);
})->with('dblayer_drivers');

it('does not run a callback after a beginning observer replaces its transaction frame', function (): void {
    dblayerAddConnectionForDriver('sqlite');
    $connection = DB::connection();
    $replaced = false;
    $ran = false;
    $listener = static function (TransactionBeginning $event) use ($connection, &$replaced): void {
        if ($event->connection === $connection && !$replaced) {
            $replaced = true;
            $connection->commitTransaction();
            $connection->begin();
        }
    };
    Events::listen('db.transaction.beginning', $listener);

    try {
        expect(function () use ($connection, &$ran): void {
            $connection->transaction(static function () use (&$ran): void {
                $ran = true;
            });
        })->toThrow(TransactionException::class, 'owned transaction boundary');
        expect($ran)->toBeFalse()
            ->and($replaced)->toBeTrue()
            ->and($connection->managedTransactionLevel())->toBe(1);
    } finally {
        Events::forget('db.transaction.beginning', $listener);
        if ($connection->managedTransactionLevel() > 0) {
            $connection->rollbackTransaction();
        }
    }
});

it('does not publish a savepoint frame after an executed observer replaces the outer transaction', function (): void {
    dblayerAddConnectionForDriver('sqlite');
    $connection = DB::connection();
    $connection->begin();
    $replaced = false;
    $listener = static function (QueryExecuted $event) use ($connection, &$replaced): void {
        if ($event->connection === $connection && !$replaced && str_starts_with(strtoupper($event->sql), 'SAVEPOINT ')) {
            $replaced = true;
            $connection->commitTransaction();
            $connection->begin();
        }
    };
    Events::listen('db.query.executed', $listener);

    try {
        expect(fn() => $connection->begin())->toThrow(TransactionException::class, 'owned transaction boundary');
        expect($replaced)->toBeTrue()
            ->and($connection->managedTransactionLevel())->toBe(1)
            ->and($connection->getPdo()->inTransaction())->toBeTrue();
    } finally {
        Events::forget('db.query.executed', $listener);
        if ($connection->managedTransactionLevel() > 0) {
            $connection->rollbackTransaction();
        }
    }
});

it('rejects manual finalization on a replacement physical writer', function (): void {
    dblayerAddConnectionForDriver('sqlite');
    $connection = DB::connection();
    $connection->begin();
    $original = $connection->getPdo();
    $connection->reconnect(true);
    $replacement = $connection->getPdo();
    $replacement->beginTransaction();
    try {
        expect(fn() => $connection->commitTransaction())->toThrow(TransactionException::class, 'owned transaction boundary')
            ->and(fn() => $connection->rollbackTransaction())->toThrow(TransactionException::class, 'owned transaction boundary')
            ->and($replacement->inTransaction())->toBeTrue()
            ->and($original->inTransaction())->toBeTrue();
    } finally {
        $replacement->rollBack();
        $original->rollBack();
        $connection->disconnect();
    }
});

it('enforces PostgreSQL read-only mode natively and restores writable transactions after failure', function (): void {
    dblayerAddConnectionForDriver('pgsql');
    $table = dblayerTable('read_only_tx');
    DB::statement("create table {$table} (id integer primary key)");

    try {
        $mode = DB::readOnlyTransaction(static fn(Connection $connection): mixed => $connection->scalar("select current_setting('transaction_read_only')"));
        expect($mode)->toBe('on');

        try {
            DB::readOnlyTransaction(static fn(Connection $connection): int|false => $connection->getPdo()->exec("insert into {$table} values (1)"));
            Assert::fail('The PostgreSQL writer accepted a write inside a read-only transaction.');
        } catch (TransactionException $failure) {
            expect($failure->nativeSqlState())->toBe('25006');
        }

        DB::transaction(static function (Connection $connection) use ($table): void {
            expect(fn(): mixed => $connection->readOnlyTransaction(static fn(): null => null))
                ->toThrow(TransactionException::class, 'top-level transaction');
            expect($connection->table($table)->insert(['id' => 2]))->toBeTrue();
        });
        expect(DB::table($table)->pluck('id'))->toBe([2]);
    } finally {
        DB::statement("drop table {$table}");
    }
});

it('rejects read-only mode on unverified drivers before invoking the callback', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);

    expect(fn(): mixed => DB::readOnlyTransaction(static fn(): never => throw new LogicException('Unexpected callback.')))
        ->toThrow(TransactionException::class, 'require PostgreSQL')
        ->and(DB::connection()->transactionLevel())->toBe(0);
})->with(['sqlite', 'mysql', 'mariadb', 'mssql']);

it('retries transaction callbacks after deadlock-like failures', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);
    $schemaDriver = dblayerConnectionDriver();
    $table = dblayerTable('jobs');

    DB::statement(
        sprintf(
            'create table %s (
            %s,
            status %s
        )',
            $table,
            dblayerAutoIncrementPrimaryKey($schemaDriver),
            dblayerStringType($schemaDriver),
        ),
    );

    $attempts = 0;

    $result = DB::transaction(
        static function (Connection $connection) use (&$attempts, $schemaDriver, $table): string {
            $attempts++;

            if ($attempts === 1) {
                throw new \RuntimeException(dblayerTransientDeadlockMessage($schemaDriver));
            }

            $connection->table($table)->insert(['status' => 'done']);

            return 'ok';
        },
        2,
    );

    expect($result)->toBe('ok');
    expect($attempts)->toBe(2);
    expect(DB::table($table)->pluck('status'))->toBe(['done']);
})->with('dblayer_drivers');

it('runs after-commit callbacks after a successful top-level transaction', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);
    $schemaDriver = dblayerConnectionDriver();
    $table = dblayerTable('after_commit');
    $observed = [];

    DB::statement(
        sprintf(
            'create table %s (%s, ref %s)',
            $table,
            dblayerAutoIncrementPrimaryKey($schemaDriver),
            dblayerStringType($schemaDriver),
        ),
    );

    DB::transaction(static function (Connection $connection) use (&$observed, $table): void {
        $connection->table($table)->insert(['ref' => 'committed']);
        DB::afterCommit(static function () use (&$observed, $table): void {
            $observed[] = DB::table($table)->count();
        });

        expect($observed)->toBe([]);
    });

    expect($observed)->toBe([1]);
})->with('dblayer_drivers');

it('runs after-commit callbacks immediately outside a transaction', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);
    $calls = 0;

    DB::afterCommit(static function () use (&$calls): void {
        $calls++;
    });

    expect($calls)->toBe(1);
})->with('dblayer_drivers');

it('discards after-commit callbacks when a transaction rolls back', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);
    $calls = 0;

    expect(static function () use (&$calls): mixed {
        return DB::transaction(static function () use (&$calls): void {
            DB::afterCommit(static function () use (&$calls): void {
                $calls++;
            });

            throw new \RuntimeException('force rollback');
        });
    })->toThrow(TransactionException::class);

    expect($calls)->toBe(0);
})->with('dblayer_drivers');

it('promotes nested callbacks and discards callbacks from rolled back savepoints', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);
    $callbacks = [];

    DB::beginTransaction();
    DB::afterCommit(static function () use (&$callbacks): void {
        $callbacks[] = 'outer-before';
    });

    DB::beginTransaction();
    DB::afterCommit(static function () use (&$callbacks): void {
        $callbacks[] = 'inner-committed';
    });
    DB::commit();

    DB::beginTransaction();
    DB::afterCommit(static function () use (&$callbacks): void {
        $callbacks[] = 'inner-rolled-back';
    });
    DB::rollBack();

    DB::afterCommit(static function () use (&$callbacks): void {
        $callbacks[] = 'outer-after';
    });

    expect($callbacks)->toBe([]);

    DB::commit();

    expect($callbacks)->toBe(['outer-before', 'inner-committed', 'outer-after']);
})->with('dblayer_drivers');

it('discards callbacks from failed transaction retry attempts', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);
    $schemaDriver = dblayerConnectionDriver();
    $attempts = 0;
    $callbacks = [];

    DB::transaction(
        static function () use (&$attempts, &$callbacks, $schemaDriver): void {
            $attempts++;
            $attempt = $attempts;
            DB::afterCommit(static function () use (&$callbacks, $attempt): void {
                $callbacks[] = $attempt;
            });

            if ($attempt === 1) {
                throw new \RuntimeException(dblayerTransientDeadlockMessage($schemaDriver));
            }
        },
        2,
    );

    expect($callbacks)->toBe([2]);
})->with('dblayer_drivers');

it('keeps committed data when an after-commit callback fails', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);
    $schemaDriver = dblayerConnectionDriver();
    $table = dblayerTable('after_commit_failure');

    DB::statement(
        sprintf(
            'create table %s (%s, ref %s)',
            $table,
            dblayerAutoIncrementPrimaryKey($schemaDriver),
            dblayerStringType($schemaDriver),
        ),
    );

    expect(static function () use ($table): mixed {
        return DB::transaction(static function (Connection $connection) use ($table): void {
            $connection->table($table)->insert(['ref' => 'committed']);
            DB::afterCommit(static function (): void {
                throw new \RuntimeException('after-commit failure');
            });
        });
    })->toThrow(\RuntimeException::class, 'after-commit failure');

    expect(DB::table($table)->count())->toBe(1);
})->with('dblayer_drivers');

it('preserves managed state when native commit or rollback fails', function (string $operation): void {
    dblayerAddConnectionForDriver('sqlite');
    DB::beginTransaction();
    $connection = DB::connection();

    try {
        if ($operation === 'commit') {
            $connection->getPdo()->rollBack();
            expect(fn() => DB::commit())->toThrow(PDOException::class);
        } else {
            $connection->getPdo()->commit();
            expect(fn() => DB::rollBack())->toThrow(PDOException::class);
        }

        $stats = DB::transactionStats();
        expect(DB::transactionLevel())->toBe(1)
            ->and(($stats['current_level'] ?? null))->toBe(1)
            ->and(($stats['in_transaction'] ?? null))->toBeTrue();
    } finally {
        $connection->disconnect();
    }
})->with(['commit', 'rollback']);

it('does not advance managed state when native transaction start returns false', function (): void {
    dblayerAddConnectionForDriver('sqlite');
    $connection = DB::connection();
    $nativePdo = $connection->getPdo();
    $pdo = new class extends PDO {
        public function __construct() {}

        #[\Override]
        public function beginTransaction(): bool
        {
            return false;
        }

        /** @return array{string,int,string} */
        #[\Override]
        public function errorInfo(): array
        {
            return ['HY000', 1, 'synthetic transaction start failure'];
        }

        #[\Override]
        public function inTransaction(): bool
        {
            return false;
        }
    };
    $pdoProperty = new ReflectionProperty($connection, 'pdo');
    $pdoProperty->setValue($connection, $pdo);

    try {
        expect(static fn() => DB::beginTransaction())
            ->toThrow(TransactionException::class, 'synthetic transaction start failure')
            ->and(DB::transactionLevel())->toBe(0)
            ->and((DB::transactionStats()['in_transaction'] ?? null))->toBeFalse();
    } finally {
        $pdoProperty->setValue($connection, $nativePdo);
    }
});

it('preserves nesting when releasing a savepoint fails', function (): void {
    dblayerAddConnectionForDriver('sqlite');
    DB::beginTransaction();
    DB::beginTransaction();
    $connection = DB::connection();

    try {
        DB::statement('RELEASE SAVEPOINT trans_1');
        expect(fn() => DB::commit())->toThrow(ConnectionException::class)
            ->and(DB::transactionLevel())->toBe(2)
            ->and((DB::transactionStats()['current_level'] ?? null))->toBe(2);
    } finally {
        $connection->disconnect();
    }
});

it('keeps transaction counters non-negative across no-op and completed operations', function (): void {
    dblayerAddConnectionForDriver('sqlite');
    DB::commit();
    DB::rollBack();
    DB::beginTransaction();
    DB::commit();
    DB::beginTransaction();
    DB::rollBack();

    $stats = DB::transactionStats();
    foreach (['total', 'committed', 'rolled_back', 'deadlocks', 'current_level', 'savepoints'] as $key) {
        $value = $stats[$key] ?? null;
        Assert::assertIsInt($value);
        expect($value)->toBeGreaterThanOrEqual(0);
    }

    expect($stats['total'] ?? null)->toBe(2)
        ->and($stats['committed'] ?? null)->toBe(1)
        ->and($stats['rolled_back'] ?? null)->toBe(1)
        ->and($stats['current_level'] ?? null)->toBe(0);
});

it('discards an uncertain commit connection without replay or masking the original failure', function (): void {
    dblayerAddConnectionForDriver('sqlite');
    $connection = DB::connection();
    $pdo = new class extends PDO {
        public function __construct() {}

        #[\Override]
        public function beginTransaction(): bool
        {
            return true;
        }

        /**
         * @throws \PDOException
         */
        #[\Override]
        public function commit(): bool
        {
            throw new PDOException('commit response lost');
        }

        /**
         * @throws \PDOException
         */
        #[\Override]
        public function rollBack(): bool
        {
            throw new PDOException('rollback connection lost');
        }

        /**
         * @throws \PDOException
         */
        #[\Override]
        public function inTransaction(): bool
        {
            throw new PDOException('transaction state unavailable');
        }
    };
    $pdoProperty = new ReflectionProperty($connection, 'pdo');
    $pdoProperty->setValue($connection, $pdo);
    $attempts = 0;
    $effects = 0;

    try {
        $connection->transaction(static function (\Infocyph\DBLayer\Connection\Connection $active) use (&$attempts, &$effects): void {
            ++$attempts;
            $active->afterCommit(static function () use (&$effects): void {
                ++$effects;
            });
        }, 3);
        throw new LogicException('Expected transaction failure.');
    } catch (TransactionException $failure) {
        expect($failure->getPrevious())->toBeInstanceOf(PDOException::class)
            ->and($failure->getPrevious()?->getMessage())->toBe('commit response lost')
            ->and($failure->getMessage())->toContain('rollback connection lost');
    }

    expect($attempts)->toBe(1)
        ->and($effects)->toBe(0)
        ->and($connection->isConnected())->toBeFalse()
        ->and($connection->transactionLevel())->toBe(0);
});

it('never replays a commit-phase error even when rollback reports success and the message is retryable', function (): void {
    dblayerAddConnectionForDriver('sqlite');
    $connection = DB::connection();
    $pdo = new class extends PDO {
        private bool $active = false;

        public function __construct() {}

        #[\Override]
        public function beginTransaction(): bool
        {
            return $this->active = true;
        }

        /** @throws PDOException */
        #[\Override]
        public function commit(): bool
        {
            throw new PDOException('database is locked');
        }

        #[\Override]
        public function inTransaction(): bool
        {
            return $this->active;
        }

        #[\Override]
        public function rollBack(): bool
        {
            $this->active = false;

            return true;
        }
    };
    (new ReflectionProperty($connection, 'pdo'))->setValue($connection, $pdo);
    $attempts = 0;
    $effects = 0;

    expect(function () use ($connection, &$attempts, &$effects): void {
        $connection->transaction(static function (Connection $active) use (&$attempts, &$effects): void {
            ++$attempts;
            $active->afterCommit(static function () use (&$effects): void {
                ++$effects;
            });
        }, 3);
    })->toThrow(TransactionException::class, 'database is locked');

    expect($attempts)->toBe(1)
        ->and($effects)->toBe(0)
        ->and($connection->isConnected())->toBeFalse()
        ->and($connection->transactionLevel())->toBe(0);
});

it('preserves exactly one native SQLite write when the commit response is lost', function (): void {
    dblayerAddConnectionForDriver('sqlite');
    $connection = DB::connection();
    $pdo = new class('sqlite::memory:') extends PDO {
        /** @throws PDOException */
        #[\Override]
        public function commit(): bool
        {
            if (!parent::commit()) {
                return false;
            }

            throw new PDOException('commit response lost after native success');
        }
    };
    $pdo->exec('CREATE TABLE uncertain_commit (id INTEGER PRIMARY KEY)');
    (new ReflectionProperty($connection, 'pdo'))->setValue($connection, $pdo);
    $cache = Cache::memory('uncertain-commit');
    $connection->setQueryCache($cache);
    $cache->remember('rows', static fn(): array => [], 60, [$connection->cacheTableTag('uncertain_commit')]);
    $attempts = 0;
    $effects = 0;

    expect(function () use ($connection, &$attempts, &$effects): void {
        $connection->transaction(static function (Connection $active) use (&$attempts, &$effects): void {
            ++$attempts;
            $active->table('uncertain_commit')->insert(['id' => 1]);
            $active->afterCommit(static function () use (&$effects): void {
                ++$effects;
            });
        }, 3);
    })->toThrow(TransactionException::class, 'commit response lost after native success');

    $statement = $pdo->query('SELECT COUNT(*) FROM uncertain_commit');
    Assert::assertInstanceOf(PDOStatement::class, $statement);
    expect((int) $statement->fetchColumn())->toBe(1)
        ->and($attempts)->toBe(1)
        ->and($effects)->toBe(0)
        ->and($connection->isConnected())->toBeFalse()
        ->and($connection->transactionLevel())->toBe(0)
        ->and($cache->has('rows'))->toBeFalse();
});

it('discards a manually managed transaction after an ambiguous native COMMIT', function (string $state, int $vendor, bool $returnsFalse): void {
    dblayerAddConnectionForDriver('sqlite');
    $connection = DB::connection();
    $pdo = new class('sqlite::memory:', $state, $vendor, $returnsFalse) extends PDO {
        public function __construct(string $dsn, private readonly string $state, private readonly int $vendor, private readonly bool $returnsFalse)
        {
            parent::__construct($dsn);
        }

        /** @throws PDOException */
        #[\Override]
        public function commit(): bool
        {
            if (!parent::commit() || $this->returnsFalse) {
                return false;
            }

            $failure = new PDOException('manual commit response lost');
            $failure->errorInfo = $this->errorInfo();

            throw $failure;
        }

        /** @return array{string,int,string} */
        #[\Override]
        public function errorInfo(): array
        {
            return [$this->state, $this->vendor, 'manual commit response lost'];
        }
    };
    $pdo->exec('CREATE TABLE manual_commit_fault (id INTEGER PRIMARY KEY)');
    (new ReflectionProperty($connection, 'pdo'))->setValue($connection, $pdo);
    $cache = Cache::memory('manual-commit-fault');
    DB::setCache($cache);
    $cache->remember('rows', static fn(): array => [], 60, ['manual-commit-rows']);
    $effects = 0;
    $connection->beginTransaction();
    $pdo->exec('INSERT INTO manual_commit_fault VALUES (1)');
    DB::invalidateCacheTagsAfterCommit(['manual-commit-rows']);
    $connection->afterCommit(static function () use (&$effects): void {
        ++$effects;
    });

    expect(fn() => $connection->commit())->toThrow(TransactionException::class, 'manual commit response lost');
    $connection->rollBack();

    $statement = $pdo->query('SELECT COUNT(*) FROM manual_commit_fault');
    Assert::assertInstanceOf(PDOStatement::class, $statement);
    expect((int) $statement->fetchColumn())->toBe(1)
        ->and($effects)->toBe(0)
        ->and($connection->isConnected())->toBeFalse()
        ->and($connection->transactionLevel())->toBe(0)
        ->and($cache->has('rows'))->toBeFalse();
})->with([
    ['08S01', 0, false],
    ['40003', 0, false],
    ['HY000', 2013, false],
    ['08007', 0, true],
]);

it('detaches both native handles even when their destructors throw', function (): void {
    dblayerAddConnectionForDriver('sqlite');
    $connection = DB::connection();

    $broken = static fn(): PDO => new class extends PDO {
        public function __construct() {}

        /** @throws PDOException */
        public function __destruct()
        {
            throw new PDOException('native close failed');
        }

        #[\Override]
        public function inTransaction(): bool
        {
            return false;
        }
    };

    (new ReflectionProperty($connection, 'pdo'))->setValue($connection, $broken());
    (new ReflectionProperty($connection, 'readPdo'))->setValue($connection, $broken());
    $connection->disconnect();

    expect($connection->isConnected())->toBeFalse()
        ->and($connection->transactionLevel())->toBe(0)
        ->and($connection->scalar('select 1'))->toBe(1);
});

it('clears both cached statement buckets even when their destructors throw', function (): void {
    dblayerAddConnectionForDriver('sqlite');
    $connection = DB::connection();
    $connection->getPdo();
    $broken = static fn(): PDOStatement => new
    /** @extends PDOStatement<array<string,mixed>> */
    class extends PDOStatement {
        public function __construct() {}

        #[\Override]
        public function closeCursor(): bool
        {
            return true;
        }

        /** @throws PDOException */
        public function __destruct()
        {
            throw new PDOException('native statement close failed');
        }
    };

    $cache = new ReflectionProperty($connection, 'statementCache');
    $cache->setValue($connection, [
        'write' => ['first' => $broken(), 'second' => $broken()],
        'read' => ['broken' => $broken()],
    ]);
    $connection->disconnect();

    expect($cache->getValue($connection))->toBe(['write' => [], 'read' => []])
        ->and($connection->isConnected())->toBeFalse()
        ->and($connection->transactionLevel())->toBe(0)
        ->and($connection->scalar('select 1'))->toBe(1);
});
