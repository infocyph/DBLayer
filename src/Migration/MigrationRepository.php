<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Migration;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\MigrationException;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\SchemaManager;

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
    public function all(): array
    {
        $rows = $this->records();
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
    public function applied(): array
    {
        $applied = [];

        foreach ($this->all() as $row) {
            $applied[$row['migration']] = $row['batch'];
        }

        return $applied;
    }

    /** @throws \Throwable */
    public function beginApply(string $migration, int $batch): void
    {
        $this->insertRecord($migration, MigrationMarker::encode($batch));
    }

    /** @throws \Throwable */
    public function beginRollback(string $migration, int $batch): void
    {
        if ($this->connection->table($this->table)->where('migration', $migration)->where('batch', $batch)
            ->update(['batch' => MigrationMarker::encode($batch, true)]) !== 1) {
            throw new MigrationException('Applied migration row is absent or changed.');
        }
    }

    /** @throws \Throwable */
    public function clearInterruptedApply(string $migration, int $batch): void
    {
        if ($this->connection->table($this->table)
            ->where('migration', $migration)->where('batch', MigrationMarker::encode($batch))
            ->delete() !== 1) {
            throw new MigrationException('Migration apply marker is absent or changed.');
        }
    }

    /** @throws \Throwable */
    public function completeApply(string $migration, int $batch): void
    {
        if ($this->connection->table($this->table)
            ->where('migration', $migration)->where('batch', MigrationMarker::encode($batch))
            ->update(['batch' => $batch, 'applied_at' => gmdate('Y-m-d H:i:s')]) !== 1) {
            throw new MigrationException('Migration apply marker is absent or changed.');
        }
    }

    /** @throws \Throwable */
    public function completeRollback(string $migration, int $batch): void
    {
        if ($this->connection->table($this->table)
            ->where('migration', $migration)->where('batch', MigrationMarker::encode($batch, true))
            ->delete() !== 1) {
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
    public function delete(string $migration): void
    {
        $this->connection->table($this->table)->where('migration', $migration)->delete();
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function ensureExists(): void
    {
        if ($this->exists()) {
            return;
        }

        new SchemaManager($this->connection)->create($this->table, static function (Blueprint $table): void {
            $table->string('migration', 255)->primary();
            $table->integer('batch');
            $table->timestamp('applied_at')->useCurrent();
            $table->index(['batch', 'migration']);
        });
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function exists(): bool
    {
        return new SchemaManager($this->connection)->hasTable($this->table);
    }

    /**
     * Nonpositive ledger entries are uncertain, not applied migrations.
     *
     * @return list<array{migration:string,batch:int,applied_at:string,operation:'apply'|'rollback'|null,intendedBatch:?int}>
     * @throws \Throwable
     */
    public function interrupted(): array
    {
        $rows = array_filter($this->records(), static fn(array $row): bool => $row['batch'] <= 0);

        return array_values(array_map(static fn(array $row): array => $row + MigrationMarker::decode($row['batch']), $rows));
    }

    /** @throws \Throwable */
    public function interruptedBatch(string $migration, string $operation): int
    {
        foreach ($this->interrupted() as $entry) {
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
    public function log(string $migration, int $batch): void
    {
        if ($batch < 1) {
            throw new MigrationException('Migration batch must be positive.');
        }
        $this->insertRecord($migration, $batch);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function nextBatch(): int
    {
        $query = $this->connection->table($this->table)->selectRaw('MAX(batch) AS maximum_batch');
        $rows = $this->connection->selectSchemaRows($query->toSql(), $query->getBindings());
        if (count($rows) !== 1 || !array_key_exists('maximum_batch', $rows[0])) {
            throw new MigrationException('Invalid migration ledger batch metadata.');
        }
        $maximum = $rows[0]['maximum_batch'];

        return $maximum === null ? 1 : $this->intValue($maximum, 'batch') + 1;
    }

    /** @throws \Throwable */
    public function restoreInterruptedRollback(string $migration, int $batch): void
    {
        if ($this->connection->table($this->table)
            ->where('migration', $migration)->where('batch', MigrationMarker::encode($batch, true))
            ->update(['batch' => $batch]) !== 1) {
            throw new MigrationException('Migration rollback marker is absent or changed.');
        }
    }

    public function table(): string
    {
        return $this->table;
    }

    /** @throws \Throwable */
    private function insertRecord(string $migration, int $batch): void
    {
        if (!$this->connection->table($this->table)->insert([
            'migration' => $migration,
            'batch' => $batch,
            'applied_at' => gmdate('Y-m-d H:i:s'),
        ])) {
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

    /**
     * @return list<array{migration:string,batch:int,applied_at:string}>
     * @throws \Throwable
     */
    private function records(): array
    {
        if (!$this->exists()) {
            return [];
        }

        $query = $this->connection
            ->table($this->table)
            ->select(['migration', 'batch', 'applied_at'])
            ->orderBy('batch')
            ->orderBy('migration');
        $rows = $this->connection->selectSchemaRows($query->toSql(), $query->getBindings());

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
