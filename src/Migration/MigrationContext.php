<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Migration;

use Closure;
use Infocyph\DBLayer\Exceptions\MigrationException;

final class MigrationContext
{
    private bool $chunksComplete = false;

    private bool $chunksStarted = false;

    /**
     * @param Closure():bool $heartbeat
     * @param (Closure(Closure(Closure():void):void):void)|null $chunk
     * @param (Closure(string,non-empty-list<string>):void)|null $ddl
     */
    public function __construct(
        public readonly bool $pretending,
        private readonly Closure $heartbeat,
        private readonly string $lockKey,
        private ?Closure $chunk = null,
        private ?Closure $ddl = null,
    ) {}

    /**
     * Refresh and verify migration ownership during a long, chunked migration.
     * @throws MigrationException
     */
    public function checkpoint(): void
    {
        if (!(($this->heartbeat)())) {
            throw MigrationException::leaseLost($this->lockKey);
        }
    }

    /**
     * @internal
     * @throws MigrationException
     */
    public function close(bool $completed = false): void
    {
        $this->chunk = null;
        $this->ddl = null;
        if ($completed && $this->chunksStarted && !$this->chunksComplete) {
            throw new MigrationException('Migration data chunks did not complete.');
        }
    }

    /**
     * Execute one trusted native DDL statement through the nontransactional migration writer.
     *
     * @param list<string> $tables Affected logical tables for cache invalidation.
     * @throws \Throwable
     */
    public function executeDdl(string $sql, array $tables): void
    {
        $ddl = $this->ddl ?? throw new MigrationException('Native migration DDL requires an active nontransactional operation.');
        if ($tables === []) {
            throw new MigrationException('Native migration DDL requires its affected tables.');
        }
        $this->checkpoint();
        $ddl($sql, $tables);
    }

    /**
     * Advance a durable cursor using at most $limit individually committed DML batches.
     * Use the migration writer for both the data change and checkpoint write.
     *
     * @param Closure(int):?int $advance Process one bounded batch or return null at exhaustion.
     * @param Closure(int):void $persist Store the next cursor in the same transaction.
     * @throws \Throwable
     */
    public function runChunks(int $cursor, int $limit, Closure $advance, Closure $persist): void
    {
        if ($this->pretending) {
            return;
        }
        $chunk = $this->chunk;
        if ($chunk === null || $this->chunksStarted || $limit < 1) {
            throw new MigrationException('Chunked work requires one positive batch budget in an active nontransactional migration.');
        }

        $this->chunksStarted = true;
        for ($batch = 0; $batch < $limit; ++$batch) {
            $this->checkpoint();
            $next = $this->advanceChunk($chunk, $cursor, $advance, $persist);
            if ($next === null) {
                $this->chunksComplete = true;

                return;
            }
            $cursor = $next;
        }

        throw new MigrationException('Migration batch budget exhausted; verify the saved checkpoint before resuming.');
    }

    /**
     * @param Closure(Closure(Closure():void):void):void $chunk
     * @param Closure(int):?int $advance
     * @param Closure(int):void $persist
     * @throws \Throwable
     */
    private function advanceChunk(Closure $chunk, int $cursor, Closure $advance, Closure $persist): ?int
    {
        $next = null;
        $chunk(function (Closure $guard) use ($cursor, $advance, $persist, &$next): void {
            $next = $advance($cursor);
            $guard();
            if ($next !== null && $next <= $cursor) {
                throw new MigrationException('The migration checkpoint cursor must strictly advance.');
            }
            if ($next !== null) {
                $persist($next);
            }
            $this->checkpoint();
        });

        return $next;
    }
}
