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
 */
final class MigrationRunner
{
    private readonly string $lockKey;

    private readonly SchemaManager $schema;

    /** @var array<string,Migration> */
    private array $migrations;

    private ?MigrationNamespace $namespace = null;

    private MigrationRepository $repository;

    /**
     * @param iterable<Migration> $migrations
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
    ) {
        if ($lockWaitSeconds < 0.0 || $leaseSeconds <= 0.0) {
            throw new \InvalidArgumentException('Migration lock wait must be non-negative and lease duration must be positive.');
        }

        $this->migrations = $this->normalize($migrations);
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

        return $this->withOwnership(function (?LockHandle $handle, PDO $writer): array {
            $this->assertWriter($writer);
            $this->schema->dropAllTables(true);
            $this->checkpoint($handle);
            $this->assertWriter($writer);
            $this->bindRepository($writer);
            $this->repository->ensureExists($writer);

            return $this->applyPending($handle, $writer);
        });
    }

    /**
     * Inspect uncertain ledger entries even when ordinary status is blocked.
     *
     * @return list<array{migration:string,batch:int,applied_at:string,operation:'apply'|'rollback'|null,intendedBatch:?int}>
     * @throws \Throwable
     */
    public function interrupted(): array
    {
        return $this->repository->interrupted();
    }

    /**
     * Compile pending migration SQL without executing it.
     *
     * @return array<string,list<array{sql:string,bindings:array<int|string,mixed>}>>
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
        $applied = $this->repository->applied();
        $preview = [];

        foreach ($this->migrations as $id => $migration) {
            if (isset($applied[$id]) || !$this->shouldRun($migration)) {
                continue;
            }

            $preview[$id] = array_values($this->connection->pretend(function () use ($migration): void {
                $migration->up($this->schema, $this->context(null, true));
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

        return $this->withOwnership(function (?LockHandle $handle, PDO $writer): array {
            $this->revertRows($this->repository->all($writer), $handle, $writer);
            $this->repository->ensureExists($writer);

            return $this->applyPending($handle, $writer);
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

        return $this->withOwnership(fn(?LockHandle $handle, PDO $writer): array => $this->revertRows($this->repository->all($writer), $handle, $writer));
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
        $this->authorize('resolve-interrupted-apply', $authorized);
        $this->withOwnership(function (?LockHandle $handle, PDO $writer) use ($migration, $completed, $verify): void {
            if ($this->schema->supportsTransactionalDdl() || !isset($this->migrations[$migration])) {
                throw new MigrationException('Interrupted apply resolution requires a registered nontransactional migration.');
            }
            $this->assertNonTransactionalBoundary($writer);
            $batch = $this->repository->interruptedBatch($migration, 'apply', $writer);
            $this->verifyInterruptedResolution($verify, $handle, $writer);
            if ($completed) {
                $this->repository->completeApply($migration, $batch, $writer);
            } else {
                $this->repository->clearInterruptedApply($migration, $batch, $writer);
            }
            $this->assertNonTransactionalBoundary($writer);
        });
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
        $this->authorize('resolve-interrupted-rollback', $authorized);
        $this->withOwnership(function (?LockHandle $handle, PDO $writer) use ($migration, $completed, $verify): void {
            if ($this->schema->supportsTransactionalDdl() || !isset($this->migrations[$migration])) {
                throw new MigrationException('Interrupted rollback resolution requires a registered nontransactional migration.');
            }
            $this->assertNonTransactionalBoundary($writer);
            $batch = $this->repository->interruptedBatch($migration, 'rollback', $writer);
            $this->verifyInterruptedResolution($verify, $handle, $writer);
            if ($completed) {
                $this->repository->completeRollback($migration, $batch, $writer);
            } else {
                $this->repository->restoreInterruptedRollback($migration, $batch, $writer);
            }
            $this->assertNonTransactionalBoundary($writer);
        });
    }

    /**
     * Roll back the most recent migration batches.
     *
     * @return list<string> rolled-back identifiers
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     * @throws \Throwable
     */
    public function rollback(int $batches = 1): array
    {
        if ($batches < 1) {
            return [];
        }

        return $this->withOwnership(function (?LockHandle $handle, PDO $writer) use ($batches): array {
            $applied = $this->repository->all($writer);
            $selected = $this->selectLatestBatches($applied, $batches);

            return $this->revertRows($selected, $handle, $writer);
        });
    }

    /**
     * Roll back one exact migration batch.
     *
     * @return list<string>
     * @throws \InvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     * @throws \Throwable
     * @throws \Throwable
     */
    public function rollbackBatch(int $batch): array
    {
        if ($batch < 1) {
            throw new \InvalidArgumentException('Migration batch must be positive.');
        }

        return $this->withOwnership(function (?LockHandle $handle, PDO $writer) use ($batch): array {
            $selected = array_filter(
                $this->repository->all($writer),
                static fn(array $row): bool => $row['batch'] === $batch,
            );

            return $this->revertRows(array_values($selected), $handle, $writer);
        });
    }

    /**
     * Apply every pending migration.
     *
     * @return list<string> applied migration identifiers
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     * @throws \Throwable
     */
    public function run(bool $step = false): array
    {
        return $this->withOwnership(function (?LockHandle $handle, PDO $writer) use ($step): array {
            $this->repository->ensureExists($writer);

            return $this->applyPending($handle, $writer, $step);
        });
    }

    /**
     * Report all registered and applied migrations.
     *
     * @return list<array{id:string,applied:bool,batch:int|null}>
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
        $applied = $this->repository->applied();
        $status = [];

        foreach ($this->migrations as $id => $_migration) {
            $status[] = [
                'id' => $id,
                'applied' => isset($applied[$id]),
                'batch' => $applied[$id] ?? null,
            ];
        }

        return $status;
    }

    private static function lockIdentityPart(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     */
    private function apply(Migration $migration, int $batch, ?LockHandle $handle, PDO $writer): void
    {
        $operation = function () use ($migration, $batch, $handle, $writer): void {
            $level = $this->connection->managedTransactionLevel();
            $token = $this->connection->managedTransactionToken();
            $this->assertTransactionalBoundary($writer, $level, $token);
            $migration->up($this->schema, $this->context($handle));
            $this->checkpoint($handle);
            $this->assertTransactionalBoundary($writer, $level, $token);
            $this->repository->log($migration->id(), $batch, $writer);
            $this->assertTransactionalBoundary($writer, $level, $token);
        };

        try {
            $this->assertWriter($writer);
            if ($this->schema->supportsTransactionalDdl()) {
                $this->connection->transaction(static fn() => $operation());
            } else {
                $this->assertNonTransactionalBoundary($writer);
                $this->repository->beginApply($migration->id(), $batch, $writer);
                $this->assertNonTransactionalBoundary($writer);
                $migration->up($this->schema, $this->context($handle));
                $this->checkpoint($handle);
                $this->assertNonTransactionalBoundary($writer);
                $this->repository->completeApply($migration->id(), $batch, $writer);
                $this->assertNonTransactionalBoundary($writer);
            }
        } catch (Throwable $error) {
            throw MigrationException::failed($migration->id(), $error);
        }
    }

    /**
     * @return list<string>
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function applyPending(?LockHandle $handle, PDO $writer, bool $step = false): array
    {
        $applied = $this->repository->applied($writer);
        $batch = $this->repository->nextBatch($writer);
        $ran = [];

        foreach ($this->migrations as $id => $migration) {
            if (isset($applied[$id]) || !$this->shouldRun($migration)) {
                continue;
            }

            $this->checkpoint($handle);
            $this->apply($migration, $batch, $handle, $writer);
            $ran[] = $id;

            if ($step) {
                ++$batch;
            }
        }

        return $ran;
    }

    /** @throws Throwable */
    private function assertNonTransactionalBoundary(?PDO $writer = null): void
    {
        if ($this->schema->supportsTransactionalDdl()) {
            return;
        }
        if ($this->connection->managedTransactionLevel() > 0 || $this->connection->hasActiveNativeTransaction()) {
            throw new MigrationException('Nontransactional migrations require an autocommit connection.');
        }
        $this->assertWriter($writer);
        $rows = $this->connection->selectSchemaRows('SELECT @@SESSION.autocommit AS autocommit_flag', [], $writer);
        $this->assertWriter($writer);
        if (count($rows) !== 1 || !in_array($rows[0]['autocommit_flag'] ?? null, [1, '1'], true)) {
            throw new MigrationException('Nontransactional migrations require verified native autocommit.');
        }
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
    private function assertWriter(?PDO $writer): void
    {
        if ($writer !== null && (!$this->connection->isConnected() || $this->connection->getPdo() !== $writer)) {
            throw new MigrationException('Migration lost its original physical writer; inspect the ledger before recovery.');
        }
        if ($writer !== null) {
            $this->namespace?->assertCurrent($this->connection, $writer);
        }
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
        $namespace = $this->namespace ?? throw new MigrationException('Migration namespace ownership is unavailable.');
        $this->repository = $this->repository->withOwnership($namespace, $writer);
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

    private function context(?LockHandle $handle, bool $pretending = false): MigrationContext
    {
        return new MigrationContext(
            $pretending,
            fn(): bool => $pretending || $handle === null
                || ($this->locks?->refresh($handle, $this->leaseSeconds) ?? false),
            $this->lockKey,
        );
    }

    /**
     * @param iterable<Migration> $migrations
     * @return array<string,Migration>
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     */
    private function normalize(iterable $migrations): array
    {
        $normalized = [];

        foreach ($migrations as $migration) {
            $id = trim($migration->id());
            if ($id === '') {
                throw new MigrationException('Migration identifiers must not be empty.');
            }

            if (isset($normalized[$id])) {
                throw MigrationException::duplicate($id);
            }

            $normalized[$id] = $migration;
        }

        ksort($normalized, SORT_STRING);

        return $normalized;
    }

    /**
     * @param list<array{migration:string,batch:int,applied_at:string}> $rows
     * @return array<string,array{migration:Migration,batch:int}>
     * @throws MigrationException
     */
    private function resolveRevertManifest(array $rows): array
    {
        $planned = [];
        foreach (array_reverse($rows) as $row) {
            $id = $row['migration'];
            $migration = $this->migrations[$id] ?? null;
            if (!$migration instanceof Migration) {
                throw new MigrationException(sprintf(
                    'Applied migration "%s" is not present in the explicit migration manifest.',
                    $id,
                ));
            }
            $planned[$id] = ['migration' => $migration, 'batch' => $row['batch']];
        }

        return $planned;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     */
    private function revert(Migration $migration, int $batch, ?LockHandle $handle, PDO $writer): void
    {
        $operation = function () use ($migration, $handle, $writer): void {
            $level = $this->connection->managedTransactionLevel();
            $token = $this->connection->managedTransactionToken();
            $this->assertTransactionalBoundary($writer, $level, $token);
            $migration->down($this->schema, $this->context($handle));
            $this->checkpoint($handle);
            $this->assertTransactionalBoundary($writer, $level, $token);
            $this->repository->delete($migration->id(), $writer);
            $this->assertTransactionalBoundary($writer, $level, $token);
        };

        try {
            $this->assertWriter($writer);
            if ($this->schema->supportsTransactionalDdl()) {
                $this->connection->transaction(static fn() => $operation());
            } else {
                $this->assertNonTransactionalBoundary($writer);
                $this->repository->beginRollback($migration->id(), $batch, $writer);
                $this->assertNonTransactionalBoundary($writer);
                $migration->down($this->schema, $this->context($handle));
                $this->checkpoint($handle);
                $this->assertNonTransactionalBoundary($writer);
                $this->repository->completeRollback($migration->id(), $batch, $writer);
                $this->assertNonTransactionalBoundary($writer);
            }
        } catch (Throwable $error) {
            throw MigrationException::failed($migration->id(), $error);
        }
    }

    /**
     * @param list<array{migration:string,batch:int,applied_at:string}> $rows
     * @return list<string>
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     */
    private function revertRows(array $rows, ?LockHandle $handle, PDO $writer): array
    {
        $planned = $this->resolveRevertManifest($rows);
        $rolledBack = [];

        foreach ($planned as $id => $entry) {
            $this->checkpoint($handle);
            $this->revert($entry['migration'], $entry['batch'], $handle, $writer);
            $rolledBack[] = $id;
        }

        return $rolledBack;
    }

    /**
     * @param list<array{migration:string,batch:int,applied_at:string}> $rows
     * @return list<array{migration:string,batch:int,applied_at:string}>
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

    private function shouldRun(Migration $migration): bool
    {
        return !$migration instanceof ConditionalMigration || $migration->shouldRun();
    }

    /**
     * @param (Closure(SchemaManager):bool)|null $verify
     * @throws Throwable
     */
    private function verifyInterruptedResolution(?Closure $verify, ?LockHandle $handle, PDO $writer): void
    {
        $this->checkpoint($handle);
        $this->assertNonTransactionalBoundary($writer);
        if ($verify !== null) {
            if ($verify($this->schema) !== true) {
                throw new MigrationException('Interrupted migration structural verification failed; the recovery marker is retained.');
            }
            $this->checkpoint($handle);
            $this->assertNonTransactionalBoundary($writer);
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
        $this->assertNonTransactionalBoundary($writer);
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
