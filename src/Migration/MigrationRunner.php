<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Migration;

use Closure;
use Infocyph\CacheLayer\Cache\Lock\LockHandle;
use Infocyph\CacheLayer\Cache\Lock\LockProviderInterface;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\MigrationException;
use Infocyph\DBLayer\Schema\SchemaManager;
use PDO;
use Throwable;

/**
 * Deterministic migration runner over an explicit, precompiled migration list.
 *
 * No filesystem or package discovery occurs here. Foundation may compile
 * application and package migration sources before constructing this runner.
 *
 * @phpstan-import-type MigrationRow from MigrationRepository
 * @psalm-import-type MigrationRow from MigrationRepository
 * @phpstan-import-type Options from MigrationManifest
 * @psalm-import-type Options from MigrationManifest
 */
final class MigrationRunner
{
    private readonly string $lockKey;

    private readonly MigrationManifest $manifest;

    private readonly SchemaManager $schema;

    private ?MigrationNamespace $namespace = null;

    private MigrationRepository $repository;

    /**
     * @param iterable<Migration> $migrations
     * @param array<array-key,string> $checksums Explicit SHA3-256 digests by migration ID.
     * @param array<array-key,Options> $options Dependencies, reversibility and per-direction operation contracts by migration ID.
     * @throws \InvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function __construct(
        private readonly Connection $connection,
        iterable $migrations,
        private readonly ?LockProviderInterface $locks = null,
        string $table = 'migrations',
        private readonly float $lockWaitSeconds = 10.0,
        private readonly float $leaseSeconds = 300.0,
        array $checksums = [],
        array $options = [],
    ) {
        if ($lockWaitSeconds < 0.0 || $leaseSeconds <= 0.0) {
            throw new \InvalidArgumentException('Migration lock wait must be non-negative and lease duration must be positive.');
        }

        $this->manifest = new MigrationManifest($migrations, $options, $checksums);
        $this->repository = new MigrationRepository($connection, $table);
        $this->schema = new SchemaManager($connection);
        $config = $connection->getConfig();
        $identity = implode("\0", [
            $connection->getDriverName(),
            self::lockIdentityPart($config->get('host', '')),
            self::lockIdentityPart($config->get('unix_socket', '')),
            self::lockIdentityPart($config->get('port', '')),
            $connection->getDatabaseName(),
            self::lockIdentityPart($config->get('schema', '')),
            $table,
        ]);
        $this->lockKey = 'dblayer:migrations:' . hash('sha256', $identity);
    }

    /**
     * Record an explicit dependency-closed set as an irreversible baseline.
     *
     * @param list<string> $migrations
     * @param list<string> $tables Logical table names represented in the snapshot.
     * @param array{driver:string,tables:array<string,mixed>} $snapshot Expected native schema snapshot.
     * @param callable(string):bool|bool $authorized
     * @throws Throwable
     */
    public function adoptBaseline(array $migrations, array $tables, array $snapshot, callable|bool $authorized = false): void
    {
        $this->authorize('adopt-baseline', $authorized);
        $selected = array_fill_keys(array_map(trim(...), $migrations), 1);
        $baseline = array_intersect_key($this->manifest->checksums, $selected);
        if ($baseline === [] || count($baseline) !== count($migrations) || $tables === []) {
            throw new MigrationException('A baseline requires distinct, registered migration IDs and explicit schema tables.');
        }
        $this->manifest->assertAppliedDependencies($selected);

        $this->withOwnership(function (?LockHandle $handle, PDO $writer) use ($tables, $snapshot, $baseline): void {
            $this->assertNonTransactionalBoundary($writer);
            $this->checkpoint($handle);
            if ($this->repository->all($writer) !== []) {
                throw new MigrationException('Baseline adoption requires an empty migration ledger.');
            }
            if ($this->schema->snapshot($tables) !== $snapshot) {
                throw new MigrationException('The database does not match the expected baseline snapshot.');
            }

            $this->checkpoint($handle);
            $this->assertNonTransactionalBoundary($writer);
            $this->repository->ensureExists($writer);
            $this->repository->prepareBaselineColumns($writer);
            $this->inTransaction($writer, function () use ($baseline, $handle, $writer): void {
                if ($this->repository->all($writer) !== []) {
                    throw new MigrationException('Baseline adoption requires an empty migration ledger.');
                }
                foreach ($baseline as $id => $checksum) {
                    $this->checkpoint($handle);
                    $this->repository->log((string) $id, 1, $writer, $checksum, baseline: true);
                }
                $this->checkpoint($handle);
            });
        });
    }

    /**
     * Record a verified legacy migration digest without calling its migration.
     *
     * @param Closure(SchemaManager):bool $verify
     * @param callable(string):bool|bool $authorized
     * @throws Throwable
     */
    public function adoptChecksum(string $migration, Closure $verify, callable|bool $authorized = false): void
    {
        $this->authorize('adopt-checksum', $authorized);
        $migration = trim($migration);
        $checksum = $this->manifest->checksums[$migration] ?? throw new MigrationException('Checksum adoption requires an explicit manifest digest.');
        $this->withOwnership(function (?LockHandle $handle, PDO $writer) use ($migration, $verify, $checksum): void {
            $this->repository->adoptChecksum($migration, $checksum, $writer, function () use ($handle, $verify, $writer): void {
                $this->checkpoint($handle);
                if ($verify($this->schema) !== true) {
                    throw new MigrationException('Legacy migration verification failed.');
                }
                $this->checkpoint($handle);
                $this->assertWriter($writer);
                if (!$this->schema->supportsTransactionalDdl()) {
                    $this->assertNonTransactionalBoundary($writer);
                }
            });
        });
    }

    /**
     * Drop all user tables and rerun migrations after explicit approval.
     *
     * @param callable(string):bool|bool $authorized
     * @return list<string>
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     * @throws \Throwable
     */
    public function fresh(callable|bool $authorized = false): array
    {
        $this->authorize('fresh', $authorized);

        return $this->withOwnership(function (?LockHandle $handle, PDO $writer) use ($authorized): array {
            $pending = $this->manifest->pending([], null);
            $this->preflight(array_keys($pending), false, $authorized, $writer);
            $this->checkpoint($handle);
            $this->assertWriter($writer);
            $this->schema->dropAllTables(true);
            $this->checkpoint($handle);
            $this->assertWriter($writer);
            $this->bindRepository($writer);

            return $this->applyPending($pending, $handle, $writer);
        });
    }

    /**
     * Inspect uncertain ledger entries even when ordinary status is blocked.
     *
     * @return list<array{migration:string,batch:int,applied_at:string,checksum?:string,baseline?:true,operation:'apply'|'rollback'|null,intendedBatch:?int}>
     * @throws \Throwable
     */
    public function interrupted(): array
    {
        return $this->repository->interrupted();
    }

    /**
     * Compile pending migration SQL without executing it.
     *
     * @return array<array-key,list<array{sql:string,bindings:array<int|string,mixed>}>>
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function pretend(): array
    {
        $applied = $this->repository->applied(manifest: $this->manifest->checksums);
        $preview = [];

        foreach ($this->manifest->runnable($this->manifest->pending($applied, null)) as $id => $migration) {
            $preview[$id] = array_values($this->connection->pretend(function () use ($migration): void {
                $migration->up($this->schema, $this->context(null, pretending: true, ddl: $this->schema->executeMigrationDdl(...)));
            }));
        }

        return $preview;
    }

    /**
     * Roll back and rerun migrations after explicit destructive approval.
     *
     * @param callable(string):bool|bool $authorized
     * @return list<string>
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     * @throws \Throwable
     */
    public function refresh(callable|bool $authorized = false): array
    {
        $this->authorize('refresh', $authorized);

        return $this->withOwnership(function (?LockHandle $handle, PDO $writer) use ($authorized): array {
            $rows = $this->repository->all($writer);
            $pending = $this->manifest->pending([], null);
            $this->preflight(array_keys($pending), false, $authorized, $writer);
            $this->revertRows($rows, $rows, $handle, $writer, $authorized);

            return $this->applyPending($pending, $handle, $writer);
        });
    }

    /**
     * Roll back every applied migration after explicit destructive approval.
     *
     * @param callable(string):bool|bool $authorized
     * @return list<string>
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     * @throws \Throwable
     */
    public function reset(callable|bool $authorized = false): array
    {
        $this->authorize('reset', $authorized);

        return $this->withOwnership(function (?LockHandle $handle, PDO $writer) use ($authorized): array {
            $rows = $this->repository->all($writer);

            return $this->revertRows($rows, $rows, $handle, $writer, $authorized);
        });
    }

    /**
     * Record an operator-verified resolution; never run migration callbacks.
     *
     * @param callable(string):bool|bool $authorized
     * @param (Closure(SchemaManager):bool)|null $verify Read-only proof of the chosen final state.
     * @throws \Throwable
     */
    public function resolveInterruptedApply(
        string $migration,
        bool $completed,
        callable|bool $authorized = false,
        ?Closure $verify = null,
    ): void {
        $this->resolveInterrupted($migration, 'apply', $completed, $authorized, $verify);
    }

    /**
     * Record an operator-verified resolution; never run migration callbacks.
     *
     * @param callable(string):bool|bool $authorized
     * @param (Closure(SchemaManager):bool)|null $verify Read-only proof of the chosen final state.
     * @throws \Throwable
     */
    public function resolveInterruptedRollback(
        string $migration,
        bool $completed,
        callable|bool $authorized = false,
        ?Closure $verify = null,
    ): void {
        $this->resolveInterrupted($migration, 'rollback', $completed, $authorized, $verify);
    }

    /**
     * Roll back the most recent migration batches.
     *
     * @param callable(string):bool|bool $authorized
     * @return list<string> rolled-back identifiers
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     * @throws \Throwable
     */
    public function rollback(int $batches = 1, callable|bool $authorized = false): array
    {
        if ($batches < 1) {
            return [];
        }

        return $this->withOwnership(function (?LockHandle $handle, PDO $writer) use ($batches, $authorized): array {
            $applied = $this->repository->all($writer);
            $selected = $this->selectLatestBatches($applied, $batches);

            return $this->revertRows($selected, $applied, $handle, $writer, $authorized);
        });
    }

    /**
     * Roll back one exact migration batch.
     *
     * @param callable(string):bool|bool $authorized
     * @return list<string>
     * @throws \InvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     * @throws \Throwable
     * @throws \Throwable
     */
    public function rollbackBatch(int $batch, callable|bool $authorized = false): array
    {
        if ($batch < 1) {
            throw new \InvalidArgumentException('Migration batch must be positive.');
        }

        return $this->withOwnership(function (?LockHandle $handle, PDO $writer) use ($batch, $authorized): array {
            $applied = $this->repository->all($writer);
            $selected = array_filter(
                $applied,
                static fn(array $row): bool => $row['batch'] === $batch,
            );

            return $this->revertRows(array_values($selected), $applied, $handle, $writer, $authorized);
        });
    }

    /**
     * Apply all pending migrations, or an exact target and its prerequisites.
     *
     * @param callable(string):bool|bool $authorized
     * @return list<string> applied migration identifiers
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     * @throws \Throwable
     */
    public function run(bool $step = false, ?string $target = null, callable|bool $authorized = false): array
    {
        return $this->withOwnership(function (?LockHandle $handle, PDO $writer) use ($step, $target, $authorized): array {
            $pending = $this->manifest->pending($this->repository->applied($writer, $this->manifest->checksums), $target);
            $this->preflight(array_keys($pending), false, $authorized, $writer);

            return $this->applyPending($pending, $handle, $writer, $step, $target);
        });
    }

    /**
     * Report all registered and applied migrations.
     *
     * @return list<array{id:string,applied:bool,batch:int|null,checksumState?:string,baseline?:true}>
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function status(): array
    {
        return $this->repository->status($this->manifest->checksums);
    }

    private static function lockIdentityPart(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @param array<array-key,Migration> $pending
     * @return list<string>
     * @throws Throwable
     */
    private function applyPending(array $pending, ?LockHandle $handle, PDO $writer, bool $step = false, ?string $target = null): array
    {
        $this->checkpoint($handle);
        $this->repository->ensureExists($writer);
        if ($pending === []) {
            return [];
        }
        if (array_filter(array_intersect_key($this->manifest->checksums, $pending)) !== []) {
            $this->repository->prepareChecksumColumn($writer);
        }
        $batch = $this->repository->nextBatch($writer);
        $ran = [];
        foreach ($this->manifest->runnable($pending, $target) as $id => $migration) {
            $this->checkpoint($handle);
            $this->transition($migration, (string) $id, $batch, $handle, $writer, rollback: false);
            $ran[] = (string) $id;
            if ($step) {
                ++$batch;
            }
        }

        return $ran;
    }

    /** @throws Throwable */
    private function assertNonTransactionalBoundary(PDO $writer): void
    {
        $this->ownedNamespace()->assertAutocommit($this->connection, $writer);
    }

    /** @throws Throwable */
    private function assertTransactionalBoundary(PDO $writer, int $level, ?\stdClass $token): void
    {
        $this->assertWriter($writer);
        if ($level < 1 || $this->connection->managedTransactionLevel() !== $level || !$writer->inTransaction()
            || $token === null || $this->connection->managedTransactionToken() !== $token) {
            throw new MigrationException('Migration lost its owned transaction boundary; inspect the schema and ledger before recovery.');
        }
    }

    /** @throws Throwable */
    private function assertWriter(PDO $writer): void
    {
        $this->ownedNamespace()->assertCurrent($this->connection, $writer);
    }

    /**
     * @param callable(string):bool|bool $authorized
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     */
    private function authorize(string $operation, callable|bool $authorized): void
    {
        $allowed = is_bool($authorized) ? $authorized : $authorized($operation);

        if (!$allowed) {
            throw MigrationException::destructiveDenied($operation);
        }
    }

    /** @throws Throwable */
    private function bindRepository(PDO $writer): void
    {
        $this->repository = $this->repository->withOwnership($this->ownedNamespace(), $writer);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     */
    private function checkpoint(?LockHandle $handle): void
    {
        if ($handle !== null && !$this->locks?->refresh($handle, $this->leaseSeconds)) {
            throw MigrationException::leaseLost($this->lockKey);
        }
    }

    /**
     * @param (Closure(Closure(Closure():void):void):void)|null $chunk
     * @param (Closure(string,non-empty-list<string>):void)|null $ddl
     */
    private function context(?LockHandle $handle, bool $pretending = false, ?Closure $chunk = null, ?Closure $ddl = null): MigrationContext
    {
        return new MigrationContext(
            $pretending,
            fn(): bool => $pretending || $handle === null
                || ($this->locks?->refresh($handle, $this->leaseSeconds) ?? false),
            $this->lockKey,
            $chunk,
            $ddl,
        );
    }

    /**
     * @param Closure(Closure():void):void $operation
     * @throws Throwable
     */
    private function inTransaction(PDO $writer, Closure $operation): void
    {
        $this->assertWriter($writer);
        $this->connection->transaction(function () use ($writer, $operation): void {
            $level = $this->connection->managedTransactionLevel();
            $token = $this->connection->managedTransactionToken();
            $guard = function () use ($writer, $level, $token): void {
                $this->assertTransactionalBoundary($writer, $level, $token);
            };
            $guard();
            $operation($guard);
            $guard();
        });
    }

    /** @throws MigrationException */
    private function ownedNamespace(): MigrationNamespace
    {
        return $this->namespace ?? throw new MigrationException('Migration namespace ownership is unavailable.');
    }

    /**
     * @param list<array-key> $ids
     * @param callable(string):bool|bool $authorized
     * @throws Throwable
     */
    private function preflight(array $ids, bool $rollback, callable|bool $authorized, PDO $writer): void
    {
        foreach ($ids as $id) {
            $policy = $this->manifest->operation((string) $id, $rollback);
            if ($policy['destructive'] ?? false) {
                $this->authorize(($rollback ? 'rollback:' : 'apply:') . $id, $authorized);
            }
            if (($policy['transactional'] ?? false) && !$this->schema->supportsTransactionalDdl()) {
                throw new MigrationException('This driver cannot provide transactional DDL.');
            }
            if (($policy['transactional'] ?? true) === false) {
                $this->assertNonTransactionalBoundary($writer);
            }
        }
    }

    /**
     * @phpstan-param 'apply'|'rollback' $operation
     * @psalm-param 'apply'|'rollback' $operation
     * @param callable(string):bool|bool $authorized
     * @param (Closure(SchemaManager):bool)|null $verify
     * @throws Throwable
     */
    private function resolveInterrupted(string $migration, string $operation, bool $completed, callable|bool $authorized, ?Closure $verify): void
    {
        $this->authorize('resolve-interrupted-' . $operation, $authorized);
        $migration = trim($migration);
        $this->withOwnership(function (?LockHandle $handle, PDO $writer) use ($migration, $operation, $completed, $verify): void {
            $this->manifest->select($migration);
            $policy = $this->manifest->operation($migration, $operation === 'rollback');
            if ($verify === null && ($this->schema->supportsTransactionalDdl() || $policy !== [])) {
                throw new MigrationException('This migration recovery requires structural verification.');
            }
            $this->assertNonTransactionalBoundary($writer);
            $entry = $this->repository->interruptedEntry($migration, $operation, $writer);
            if (isset($entry['checksum'])) {
                MigrationRepository::assertChecksum($migration, $entry['checksum'], $this->manifest->checksums[$migration] ?? null);
            }
            $this->verify($verify, $handle, fn() => $this->assertNonTransactionalBoundary($writer));
            $resolve = match ([$operation, $completed]) {
                ['apply', true] => $this->repository->completeApply(...),
                ['apply', false] => $this->repository->clearInterruptedApply(...),
                ['rollback', true] => $this->repository->completeRollback(...),
                ['rollback', false] => $this->repository->restoreInterruptedRollback(...),
            };
            $resolve($entry['migration'], $entry['intendedBatch'], $writer);
            $this->assertNonTransactionalBoundary($writer);
        });
    }

    /**
     * @param list<MigrationRow> $rows
     * @param list<MigrationRow> $all
     * @param callable(string):bool|bool $authorized
     * @return list<string>
     * @throws Throwable
     */
    private function revertRows(array $rows, array $all, ?LockHandle $handle, PDO $writer, callable|bool $authorized): array
    {
        $planned = $this->manifest->rollbackPlan($rows, $all);
        $this->preflight(array_keys($planned), true, $authorized, $writer);
        $registered = $this->manifest->select();
        foreach ($planned as $id => $row) {
            $this->checkpoint($handle);
            $this->transition($registered[$id], $row['migration'], $row['batch'], $handle, $writer, rollback: true);
        }

        return array_map(strval(...), array_keys($planned));
    }

    /**
     * @param list<MigrationRow> $rows
     * @return list<MigrationRow>
     */
    private function selectLatestBatches(array $rows, int $batches): array
    {
        $batchNumbers = array_values(array_unique(array_column($rows, 'batch')));
        rsort($batchNumbers, SORT_NUMERIC);
        $selected = array_flip(array_slice($batchNumbers, 0, $batches));

        return array_values(array_filter(
            $rows,
            static fn(array $row): bool => isset($selected[$row['batch']]),
        ));
    }

    /** @throws MigrationException */
    private function transition(Migration $migration, string $ledgerId, int $batch, ?LockHandle $handle, PDO $writer, bool $rollback): void
    {
        $id = trim($ledgerId);
        $policy = $this->manifest->operation($id, $rollback);
        $change = $rollback ? $migration->down(...) : $migration->up(...);
        $checksum = $this->manifest->checksums[$id] ?? null;

        try {
            if ($policy['transactional'] ?? $this->schema->supportsTransactionalDdl()) {
                $this->inTransaction($writer, function (Closure $guard) use ($change, $ledgerId, $batch, $handle, $writer, $rollback, $checksum, $policy): void {
                    $change($this->schema, $this->context($handle));
                    $this->verify($policy['verify'] ?? null, $handle, $guard);
                    if ($rollback) {
                        $this->repository->delete($ledgerId, $writer);
                    } else {
                        $this->repository->log($ledgerId, $batch, $writer, $checksum);
                    }
                });

                return;
            }

            $guard = function () use ($writer): void {
                $this->assertNonTransactionalBoundary($writer);
            };
            $guard();
            if ($rollback) {
                $this->repository->beginRollback($ledgerId, $batch, $writer);
            } else {
                $this->repository->beginApply($ledgerId, $batch, $writer, $checksum);
            }
            $guard();
            $context = $this->context(
                $handle,
                chunk: function (Closure $work) use ($writer, $guard): void {
                    $guard();
                    $this->inTransaction($writer, $work);
                    $guard();
                },
                ddl: function (string $sql, array $tables) use ($writer, $handle, $guard): void {
                    $this->schema->executeMigrationDdl($sql, $tables, $writer, function () use ($handle, $guard): void {
                        $this->checkpoint($handle);
                        $guard();
                    });
                    $guard();
                },
            );

            try {
                $change($this->schema, $context);
                $context->close(completed: true);
            } finally {
                $context->close();
            }
            $this->verify($policy['verify'] ?? null, $handle, $guard);
            $complete = $rollback ? $this->repository->completeRollback(...) : $this->repository->completeApply(...);
            $complete($ledgerId, $batch, $writer);
            $guard();
        } catch (Throwable $error) {
            throw MigrationException::failed($id, $error);
        }
    }

    /**
     * @param (Closure(SchemaManager):bool)|null $verify
     * @param Closure():void $guard
     * @throws Throwable
     */
    private function verify(?Closure $verify, ?LockHandle $handle, Closure $guard): void
    {
        $this->checkpoint($handle);
        $guard();
        if ($verify !== null) {
            if (!$verify($this->schema)) {
                throw new MigrationException('Migration structural verification failed.');
            }
            $this->checkpoint($handle);
            $guard();
        }
    }

    /**
     * @template TResult
     * @param Closure(?LockHandle,PDO):TResult $operation
     * @return TResult
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     * @throws \Throwable
     */
    private function withOwnership(Closure $operation): mixed
    {
        if ($this->namespace !== null) {
            throw new MigrationException('A migration operation is already active on this runner.');
        }
        $writer = $this->connection->getPdo();
        $this->namespace = MigrationNamespace::capture($this->connection, $writer);
        $repository = $this->repository;

        try {
            $this->bindRepository($writer);

            return $this->withWriterOwnership($operation, $writer);
        } finally {
            $this->repository = $repository;
            $this->namespace = null;
        }
    }

    /**
     * @template TResult
     * @param Closure(?LockHandle,PDO):TResult $operation
     * @return TResult
     * @throws Throwable
     */
    private function withWriterOwnership(Closure $operation, PDO $writer): mixed
    {
        if (!$this->schema->supportsTransactionalDdl()) {
            $this->assertNonTransactionalBoundary($writer);
        }
        $this->assertWriter($writer);
        if ($this->locks === null) {
            $result = $operation(null, $writer);
            $this->assertWriter($writer);

            return $result;
        }

        $handle = $this->locks->acquire($this->lockKey, $this->lockWaitSeconds, $this->leaseSeconds);
        if (!$handle instanceof LockHandle) {
            throw MigrationException::lockUnavailable($this->lockKey);
        }

        try {
            $this->assertWriter($writer);
            $result = $operation($handle, $writer);
            $this->assertWriter($writer);
        } catch (Throwable $primary) {
            try {
                $this->locks->release($handle);
            } catch (Throwable $cleanup) {
                throw MigrationException::cleanupAlsoFailed($primary, $cleanup);
            }

            throw $primary;
        }

        try {
            $this->locks->release($handle);
        } catch (Throwable $cleanup) {
            throw new MigrationException('Migration lock release failed: ' . $cleanup->getMessage(), 0, $cleanup);
        }

        return $result;
    }
}
