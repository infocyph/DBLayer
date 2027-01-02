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
 * @phpstan-type MigrationRow array{migration:string,batch:int,applied_at:string,checksum?:string,baseline?:true}
 * @psalm-type MigrationRow = array{migration:string,batch:int,applied_at:string,checksum?:string,baseline?:true}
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
     * @internal @throws MigrationException
     *
     * @throws MigrationException
     */
    public static function assertChecksum(string $migration, ?string $recorded, ?string $expected): void
    {
        if ($recorded !== $expected) {
            throw new MigrationException(sprintf(
                'Migration "%s" %s.',
                $migration,
                $recorded === null ? 'requires checksum adoption' : 'has a checksum that differs from the manifest',
            ));
        }
    }

    /**
     * @internal @throws MigrationException
     *
     * @throws MigrationException
     */
    public static function validatedChecksum(string $checksum): string
    {
        if (preg_match('/\A[0-9a-f]{64}\z/D', $checksum) !== 1) {
            throw new MigrationException('Migration checksums must be lowercase SHA3-256 hexadecimal digests.');
        }

        return $checksum;
    }

    /**
     * @internal
     * @param \Closure():void $verify
     * @throws Throwable
     */
    public function adoptChecksum(string $migration, string $checksum, PDO $writer, \Closure $verify): void
    {
        $row = $this->appliedRows($writer)[$migration] ?? throw new MigrationException('Checksum adoption requires an applied migration.');
        if (isset($row['checksum'])) {
            self::assertChecksum($migration, $row['checksum'], $checksum);

            return;
        }

        $verify();
        $this->prepareChecksumColumn($writer);
        $query = $this->connection->table($this->table)->where('migration', $row['migration'])->where('batch', $row['batch'])->whereNull('checksum');
        if ($this->mutate($query->toUpdatePayload(['checksum' => self::validatedChecksum($checksum)]), $writer) !== 1) {
            throw new MigrationException('The unverified migration ledger row is absent or changed.');
        }
    }

    /**
     * @return list<MigrationRow>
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
     * @param array<array-key,string|null>|null $manifest
     * @return array<array-key,int> migration => batch
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function applied(?PDO $writer = null, ?array $manifest = null): array
    {
        $applied = [];

        foreach ($this->all($writer) as $row) {
            $id = trim($row['migration']);
            if ($manifest !== null && array_key_exists($id, $manifest)) {
                self::assertChecksum($id, $row['checksum'] ?? null, $manifest[$id]);
            }
            $applied[$id] = $row['batch'];
        }

        return $applied;
    }

    /** @throws \Throwable */
    public function beginApply(string $migration, int $batch, ?PDO $writer = null, ?string $checksum = null): void
    {
        $this->insertRecord($migration, MigrationMarker::encode($batch), $writer, $checksum);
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
            $table->string('checksum', 64)->nullable();
            $table->integer('baseline')->nullable();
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
     * @return list<array{migration:string,batch:int,applied_at:string,checksum?:string,baseline?:true,operation:'apply'|'rollback'|null,intendedBatch:?int}>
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
        return $this->interruptedEntry($migration, $operation, $writer)['intendedBatch'];
    }

    /**
     * Read a recovery marker by its manifest identity and retain its physical key.
     * @internal
     * @return array{migration:string,batch:int,applied_at:string,checksum?:string,baseline?:true,operation:'apply'|'rollback'|null,intendedBatch:int}
     * @throws Throwable
     */
    public function interruptedEntry(string $migration, string $operation, ?PDO $writer = null): array
    {
        foreach ($this->interrupted($writer) as $entry) {
            if (trim($entry['migration']) === trim($migration) && $entry['operation'] === $operation && $entry['intendedBatch'] !== null) {
                return $entry;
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
    public function log(string $migration, int $batch, ?PDO $writer = null, ?string $checksum = null, bool $baseline = false): void
    {
        if ($batch < 1) {
            throw new MigrationException('Migration batch must be positive.');
        }
        $this->insertRecord($migration, $batch, $writer, $checksum, $baseline);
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

    /**
     * @internal
     * @throws Throwable
     */
    public function prepareBaselineColumns(PDO $writer): void
    {
        if (in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->namespaceGuard($writer);
            MySQLLedgerTarget::assertTransactional($writer, TablePrefixMapper::physicalTable($this->table, $this->connection->getTablePrefix()));
        }

        $this->prepareChecksumColumn($writer);
        $this->prepareLedgerColumn($writer, 'baseline', static fn(Blueprint $table) => $table->integer('baseline')->nullable());
    }

    /**
     * @internal
     * @throws Throwable
     */
    public function prepareChecksumColumn(PDO $writer): void
    {
        $this->prepareLedgerColumn($writer, 'checksum', static fn(Blueprint $table) => $table->string('checksum', 64)->nullable());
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

    /**
     * @internal
     * @param array<array-key,string|null> $manifest
     * @return list<array{id:string,applied:bool,batch:int|null,checksumState?:string,baseline?:true}>
     * @throws Throwable
     */
    public function status(array $manifest): array
    {
        $applied = $this->appliedRows();
        $status = [];
        foreach ($manifest as $id => $expected) {
            $row = [
                'id' => (string) $id,
                'applied' => isset($applied[$id]),
                'batch' => $applied[$id]['batch'] ?? null,
            ];
            if ($applied[$id]['baseline'] ?? false) {
                $row['baseline'] = true;
            }
            $recorded = $applied[$id]['checksum'] ?? null;
            if ($recorded !== null || $expected !== null) {
                $row['checksumState'] = match (true) {
                    !isset($applied[$id]) => 'pending',
                    $recorded === null => 'unverified',
                    $recorded === $expected => 'verified',
                    default => 'mismatch',
                };
            }
            $status[] = $row;
        }

        return $status;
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

    /**
     * @return array<array-key,MigrationRow>
     * @throws Throwable
     */
    private function appliedRows(?PDO $writer = null): array
    {
        $rows = [];
        foreach ($this->all($writer) as $row) {
            $rows[trim($row['migration'])] = $row;
        }

        return $rows;
    }

    /** @throws MigrationException */
    private function baselineFlag(mixed $value, int $batch): true
    {
        if ($this->intValue($value, 'baseline') !== 1 || $batch <= 0) {
            throw new MigrationException('Invalid migration baseline ledger entry.');
        }

        return true;
    }

    /** @throws \Throwable */
    private function insertRecord(string $migration, int $batch, ?PDO $writer, ?string $checksum, bool $baseline = false): void
    {
        $row = [
            'migration' => $migration,
            'batch' => $batch,
            'applied_at' => gmdate('Y-m-d H:i:s'),
        ];
        if ($checksum !== null) {
            $row['checksum'] = self::validatedChecksum($checksum);
        }
        if ($baseline) {
            $row['baseline'] = 1;
        }
        if ($this->mutate($this->connection->table($this->table)->toInsertPayload($row), $writer) !== 1) {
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
     * @param \Closure(Blueprint):mixed $define
     * @throws Throwable
     */
    private function prepareLedgerColumn(PDO $writer, string $column, \Closure $define): void
    {
        $schema = new SchemaManager($this->connection);
        $guard = $this->namespaceGuard($writer);
        if ($schema->hasColumn($this->table, $column, $writer, $guard)) {
            return;
        }

        foreach ($schema->toSql($this->table, false, $define) as $statement) {
            $this->connection->executePinnedSchemaStatement($statement, $writer, $guard);
        }
        $guard();
        $this->invalidateLedgerCache();
    }

    /**
     * @return list<MigrationRow>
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
            ->orderBy('batch')
            ->orderBy('migration');
        $rows = $this->connection->selectSchemaRows($query->toSql(), $query->getBindings(), $writer, $assertNamespace);
        $assertNamespace();

        $records = [];
        $seen = [];
        foreach ($rows as $row) {
            $migration = $this->stringValue($row['migration'] ?? null, 'migration');
            $id = trim($migration);
            if ($id === '' || isset($seen[$id])) {
                throw new MigrationException('The migration ledger contains an empty or ambiguous manifest identity.');
            }
            $seen[$id] = true;
            $record = [
                'migration' => $migration,
                'batch' => $this->intValue($row['batch'] ?? null, 'batch'),
                'applied_at' => $this->stringValue($row['applied_at'] ?? null, 'applied_at'),
            ];
            if (($row['checksum'] ?? null) !== null) {
                $record['checksum'] = self::validatedChecksum($this->stringValue($row['checksum'], 'checksum'));
            }
            if (($row['baseline'] ?? null) !== null) {
                $record['baseline'] = $this->baselineFlag($row['baseline'], $record['batch']);
            }
            $records[] = $record;
        }

        return $records;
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
