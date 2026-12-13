<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;

/**
 * @return array{string, Connection, Connection}
 * @throws \RuntimeException
 * @throws \InvalidArgumentException
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \Infocyph\DBLayer\Exceptions\SecurityException
 * @throws \Throwable
 * @throws \Infocyph\DBLayer\Exceptions\QueryException
 */
function dblayerStatementCleanupConnections(bool $cache): array
{
    $path = tempnam(sys_get_temp_dir(), 'dblayer-statement-cleanup-');
    if ($path === false) {
        throw new RuntimeException('Unable to allocate the statement cleanup database.');
    }
    $config = ConnectionConfig::fromArray([
        'driver' => 'sqlite',
        'database' => $path,
        'statement_cache_enabled' => $cache,
        'options' => [PDO::ATTR_TIMEOUT => 0],
    ]);
    $connection = new Connection($config);
    $connection->statement('CREATE TABLE cleanup_probe (id INTEGER PRIMARY KEY, value INTEGER)');
    $connection->insert('INSERT INTO cleanup_probe (id, value) VALUES (1, 1)');

    return [$path, $connection, new Connection($config)];
}

it('resets failed statements before a query retry and reports fresh affected row counts', function (
    bool $cache,
    string $ignoreArguments,
    string $operation,
): void {
    $previous = ini_set('zend.exception_ignore_args', $ignoreArguments);
    [$path, $connection, $blocker] = dblayerStatementCleanupConnections($cache);
    $failures = [];
    $sql = $operation === 'delete'
        ? 'DELETE FROM cleanup_probe WHERE id = ?'
        : 'UPDATE cleanup_probe SET value = 2 WHERE id = ? AND value = 1';

    $mutate = static fn(): int => $operation === 'delete'
        ? $connection->delete($sql, [1])
        : $connection->update($sql, [1]);

    try {
        $blocker->begin();
        $blocker->update('UPDATE cleanup_probe SET value = value WHERE id = 1');
        $first = $connection->withQueryRetryPolicy(
            static function (Throwable $failure, int $attempt) use ($blocker, &$failures): bool {
                $failures[] = $failure;
                if ($attempt === 2) {
                    $blocker->rollBack();
                }

                return $attempt <= 2;
            },
            $mutate,
        );

        expect($failures)->toHaveCount(2)
            ->and($first)->toBe(1)
            ->and($mutate())->toBe(0)
            ->and(dblayerTestInt($connection->scalar('SELECT COUNT(*) FROM cleanup_probe WHERE value = 1')))->toBe(0);
    } finally {
        $connection->disconnect();
        $blocker->disconnect();
        unlink($path);
        ini_set('zend.exception_ignore_args', $previous);
    }
})->with([false, true])->with(['0', '1'])->with(['delete', 'update']);

it('resets failed statements before transaction rollback and retry commit', function (
    bool $cache,
    string $ignoreArguments,
): void {
    $previous = ini_set('zend.exception_ignore_args', $ignoreArguments);
    [$path, $connection, $blocker] = dblayerStatementCleanupConnections($cache);
    $attempts = 0;

    try {
        $result = $connection->transaction(static function (Connection $current) use ($blocker, &$attempts): int {
            $attempts++;
            if ($attempts === 1) {
                $blocker->begin();
                $blocker->update('UPDATE cleanup_probe SET value = value WHERE id = 1');
                try {
                    return $current->update('UPDATE cleanup_probe SET value = 2 WHERE id = 1');
                } finally {
                    $blocker->rollBack();
                }
            }

            return $current->update('UPDATE cleanup_probe SET value = 2 WHERE id = 1');
        }, 2);

        $stats = $connection->transactionStats();
        expect($attempts)->toBe(2)
            ->and($result)->toBe(1)
            ->and($stats['committed'] ?? null)->toBe(1)
            ->and($stats['rolled_back'] ?? null)->toBe(1)
            ->and(dblayerTestInt($connection->scalar('SELECT value FROM cleanup_probe WHERE id = 1')))->toBe(2);
    } finally {
        $connection->disconnect();
        $blocker->disconnect();
        unlink($path);
        ini_set('zend.exception_ignore_args', $previous);
    }
})->with([false, true])->with(['0', '1']);

it('never retries a native atomic claim blocked by an independent writer', function (bool $cache, bool $anyUnique): void {
    [$path, $connection, $blocker] = dblayerStatementCleanupConnections($cache);
    $attempts = 0;
    $claim = static fn(): bool => $anyUnique
        ? $connection->table('cleanup_probe')->insertIfAbsentAny(['id' => 2, 'value' => 2])
        : $connection->table('cleanup_probe')->insertIfAbsent(['id' => 2, 'value' => 2], ['id']);
    $policy = static function () use (&$attempts): bool {
        $attempts++;

        return false;
    };
    try {
        $blocker->begin();
        $blocker->update('UPDATE cleanup_probe SET value = 3 WHERE id = 1');
        $connection->withQueryRetryPolicy($policy, static function () use ($claim): void {
            expect($claim)->toThrow(\Infocyph\DBLayer\Exceptions\QueryException::class);
        });
        expect($attempts)->toBe(0)
            ->and($connection->managedTransactionLevel())->toBe(0)
            ->and($connection->getPdo()->inTransaction())->toBeFalse();
        $blocker->rollBack();

        expect($connection->table('cleanup_probe')->count())->toBe(1)
            ->and($claim())->toBeTrue()
            ->and($claim())->toBeFalse()
            ->and($connection->table('cleanup_probe')->count())->toBe(2);
    } finally {
        $connection->disconnect();
        $blocker->disconnect();
        unlink($path);
    }
})->with([false, true])->with([false, true]);
