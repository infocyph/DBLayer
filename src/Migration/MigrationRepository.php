<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Migration;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Driver\Support\TablePrefixMapper;
use Infocyph\DBLayer\Exceptions\MigrationException;
use Infocyph\DBLayer\Query\Core\QueryPayload;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\SchemaManager;
use PDO;
use Throwable;

/**
 * Persistent migration ledger for one connection.
 */
final readonly class MigrationRepository
{
    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public function __construct(
        private Connection $connection,
        private string $table = 'migrations',
        private ?MigrationNamespace $ownedNamespace = null,
        private ?PDO $ownedWriter = null,
        private ?NetworkLedgerRelation $ownedRelation = null,
    ) {
        Blueprint::assertIdentifier($table);
    }

    /**
     * @return list<array{migration:string,batch:int,applied_at:string}>
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function all(?PDO $writer = null): array
    {
        $rows = $this->records($writer);
        foreach ($rows as $row) {
            if ($row['batch'] <= 0) {
                throw new MigrationException(sprintf('Migration "%s" has an interrupted or invalid ledger entry; explicit recovery is required.', $row['migration']));
            }
        }

        return $rows;
    }

    /**
     * @return array<string,int> migration => batch
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function applied(?PDO $writer = null): array
    {
        $applied = [];

        foreach ($this->all($writer) as $row) {
            $applied[$row['migration']] = $row['batch'];
        }

        return $applied;
    }

    /** @throws \Throwable */
    public function beginApply(string $migration, int $batch, ?PDO $writer = null): void
    {
        $this->insertRecord($migration, MigrationMarker::encode($batch), $writer);
    }

    /** @throws \Throwable */
    public function beginRollback(string $migration, int $batch, ?PDO $writer = null): void
    {
        if ($this->mutate($this->connection->table($this->table)->where('migration', $migration)->where('batch', $batch)
            ->toUpdatePayload(['batch' => MigrationMarker::encode($batch, true)]), $writer) !== 1) {
            throw new MigrationException('Applied migration row is absent or changed.');
        }
    }

    /** @throws \Throwable */
    public function clearInterruptedApply(string $migration, int $batch, ?PDO $writer = null): void
    {
        if ($this->mutate($this->connection->table($this->table)
            ->where('migration', $migration)->where('batch', MigrationMarker::encode($batch))
            ->toDeletePayload(), $writer) !== 1) {
            throw new MigrationException('Migration apply marker is absent or changed.');
        }
    }

    /** @throws \Throwable */
    public function completeApply(string $migration, int $batch, ?PDO $writer = null): void
    {
        if ($this->mutate($this->connection->table($this->table)
            ->where('migration', $migration)->where('batch', MigrationMarker::encode($batch))
            ->toUpdatePayload(['batch' => $batch, 'applied_at' => gmdate('Y-m-d H:i:s')]), $writer) !== 1) {
            throw new MigrationException('Migration apply marker is absent or changed.');
        }
    }

    /** @throws \Throwable */
    public function completeRollback(string $migration, int $batch, ?PDO $writer = null): void
    {
        if ($this->mutate($this->connection->table($this->table)
            ->where('migration', $migration)->where('batch', MigrationMarker::encode($batch, true))
            ->toDeletePayload(), $writer) !== 1) {
            throw new MigrationException('Migration rollback marker is absent or changed.');
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function delete(string $migration, ?PDO $writer = null): void
    {
        $this->mutate($this->connection->table($this->table)->where('migration', $migration)->toDeletePayload(), $writer);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function ensureExists(?PDO $writer = null): void
    {
        $writer ??= $this->connection->getPdo();
        $assertNamespace = $this->namespaceGuard($writer);
        if ($this->ledgerExists($writer, $assertNamespace)) {
            return;
        }

        new SchemaManager($this->connection)->create($this->table, static function (Blueprint $table): void {
            $table->string('migration', 255)->primary();
            $table->integer('batch');
            $table->timestamp('applied_at')->useCurrent();
            $table->index(['batch', 'migration']);
        }, $writer, $assertNamespace);
        $assertNamespace();
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function exists(?PDO $writer = null): bool
    {
        $writer ??= $this->connection->getPdo();

        return $this->ledgerExists($writer, $this->namespaceGuard($writer));
    }

    /**
     * Nonpositive ledger entries are uncertain, not applied migrations.
     *
     * @return list<array{migration:string,batch:int,applied_at:string,operation:'apply'|'rollback'|null,intendedBatch:?int}>
     * @throws \Throwable
     */
    public function interrupted(?PDO $writer = null): array
    {
        $rows = array_filter($this->records($writer), static fn(array $row): bool => $row['batch'] <= 0);

        return array_values(array_map(static fn(array $row): array => $row + MigrationMarker::decode($row['batch']), $rows));
    }

    /** @throws \Throwable */
    public function interruptedBatch(string $migration, string $operation, ?PDO $writer = null): int
    {
        foreach ($this->interrupted($writer) as $entry) {
            if ($entry['migration'] === $migration && $entry['operation'] === $operation && $entry['intendedBatch'] !== null) {
                return $entry['intendedBatch'];
            }
        }

        throw new MigrationException('No matching interrupted ' . $operation . ' marker exists.');
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function log(string $migration, int $batch, ?PDO $writer = null): void
    {
        if ($batch < 1) {
            throw new MigrationException('Migration batch must be positive.');
        }
        $this->insertRecord($migration, $batch, $writer);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function nextBatch(?PDO $writer = null): int
    {
        $writer ??= $this->connection->getPdo();
        $assertNamespace = $this->namespaceGuard($writer);
        $query = $this->connection->table($this->table)->selectRaw('MAX(batch) AS maximum_batch');
        $rows = $this->connection->selectSchemaRows($query->toSql(), $query->getBindings(), $writer, $assertNamespace);
        $assertNamespace();
        if (count($rows) !== 1 || !array_key_exists('maximum_batch', $rows[0])) {
            throw new MigrationException('Invalid migration ledger batch metadata.');
        }
        if ($rows[0]['maximum_batch'] === null) {
            return 1;
        }
        $maximum = $this->intValue($rows[0]['maximum_batch'], 'batch');
        if ($maximum === PHP_INT_MAX) {
            throw new MigrationException('Migration ledger batch number is exhausted.');
        }

        return $maximum + 1;
    }

    /** @throws \Throwable */
    public function restoreInterruptedRollback(string $migration, int $batch, ?PDO $writer = null): void
    {
        if ($this->mutate($this->connection->table($this->table)
            ->where('migration', $migration)->where('batch', MigrationMarker::encode($batch, true))
            ->toUpdatePayload(['batch' => $batch]), $writer) !== 1) {
            throw new MigrationException('Migration rollback marker is absent or changed.');
        }
    }

    public function table(): string
    {
        return $this->table;
    }

    /**
     * Bind the ledger to the runner's original native writer and namespace.
     *
     * @internal
     * @throws Throwable
     */
    public function withOwnership(MigrationNamespace $namespace, PDO $writer): self
    {
        $namespace->assertCurrent($this->connection, $writer);

        return new self($this->connection, $this->table, $namespace, $writer, $this->newNetworkRelation());
    }

    /** @throws \Throwable */
    private function insertRecord(string $migration, int $batch, ?PDO $writer = null): void
    {
        if ($this->mutate($this->connection->table($this->table)->toInsertPayload([
            'migration' => $migration,
            'batch' => $batch,
            'applied_at' => gmdate('Y-m-d H:i:s'),
        ]), $writer) !== 1) {
            throw new MigrationException('Migration ledger insert failed.');
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     */
    private function intValue(mixed $value, string $column): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/D', $value) === 1) {
            return filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE)
                ?? throw new MigrationException(sprintf('Migration ledger column "%s" is outside the integer range.', $column));
        }

        throw new MigrationException(sprintf('Migration ledger column "%s" must contain an integer.', $column));
    }

    /** @throws Throwable */
    private function invalidateLedgerCache(): void
    {
        if ($this->connection->hasQueryCache()) {
            $this->connection->invalidateQueryCacheTagsAfterCommit([$this->connection->cacheTableTag($this->table)]);
        }
    }

    /**
     * @param \Closure():void $assertNamespace
     * @throws Throwable
     */
    private function ledgerExists(PDO $writer, \Closure $assertNamespace): bool
    {
        $exists = new SchemaManager($this->connection)->hasTable($this->table, $writer, $assertNamespace);
        $assertNamespace();

        return $exists;
    }

    /** @throws Throwable */
    private function mutate(QueryPayload $payload, ?PDO $writer): int
    {
        $writer ??= $this->connection->getPdo();
        $assertNamespace = $this->namespaceGuard($writer);
        $compiled = $this->connection->getCompiler()->compile($payload);

        try {
            $affected = $this->connection->executePinnedLedgerMutation(
                $compiled,
                $writer,
                $assertNamespace,
            );
            $assertNamespace();
        } catch (Throwable $primary) {
            try {
                $this->invalidateLedgerCache();
            } catch (Throwable $cleanup) {
                throw MigrationException::cleanupAlsoFailed($primary, $cleanup);
            }

            throw $primary;
        }
        if ($affected > 0) {
            $this->invalidateLedgerCache();
        }

        return $affected;
    }

    /**
     * @return \Closure():void
     * @throws Throwable
     */
    private function namespaceGuard(PDO $writer): \Closure
    {
        if ($this->ownedWriter !== null && $writer !== $this->ownedWriter) {
            throw new MigrationException('Migration ledger lost its original physical writer.');
        }
        $namespace = $this->ownedNamespace ?? MigrationNamespace::capture($this->connection, $writer);
        $driver = $this->connection->getDriverName();
        $table = TablePrefixMapper::physicalTable($this->table, $this->connection->getTablePrefix());
        $relation = $this->ownedRelation ?? $this->newNetworkRelation();
        $guard = function () use ($namespace, $writer, $driver, $table, $relation): void {
            $namespace->assertCurrent($this->connection, $writer);
            match ($driver) {
                'sqlite' => SQLiteLedgerTarget::assertSafe($writer, $table),
                'mysql', 'mariadb' => MySQLLedgerTarget::assertSafe($writer, $table),
                default => null,
            };
            $relation?->assertCurrent($writer, $table);
        };
        $guard();

        return $guard;
    }

    /** @throws \Infocyph\DBLayer\Exceptions\ConnectionException */
    private function newNetworkRelation(): ?NetworkLedgerRelation
    {
        $driver = $this->connection->getDriverName();

        return in_array($driver, ['pgsql', 'mssql'], true) ? new NetworkLedgerRelation($driver) : null;
    }

    /**
     * @return list<array{migration:string,batch:int,applied_at:string}>
     * @throws \Throwable
     */
    private function records(?PDO $writer = null): array
    {
        $writer ??= $this->connection->getPdo();
        $assertNamespace = $this->namespaceGuard($writer);
        if (!$this->ledgerExists($writer, $assertNamespace)) {
            return [];
        }

        $query = $this->connection
            ->table($this->table)
            ->select(['migration', 'batch', 'applied_at'])
            ->orderBy('batch')
            ->orderBy('migration');
        $rows = $this->connection->selectSchemaRows($query->toSql(), $query->getBindings(), $writer, $assertNamespace);
        $assertNamespace();

        return array_map(
            fn(array $row): array => [
                'migration' => $this->stringValue($row['migration'] ?? null, 'migration'),
                'batch' => $this->intValue($row['batch'] ?? null, 'batch'),
                'applied_at' => $this->stringValue($row['applied_at'] ?? null, 'applied_at'),
            ],
            $rows,
        );
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\MigrationException
     */
    private function stringValue(mixed $value, string $column): string
    {
        if (!is_string($value)) {
            throw new MigrationException(sprintf('Migration ledger column "%s" must contain a string.', $column));
        }

        return $value;
    }
}
