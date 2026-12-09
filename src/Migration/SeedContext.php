<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Migration;

use Closure;
use Infocyph\DBLayer\Connection\Connection;

/**
 * Context shared by a seed tree running inside one transaction boundary.
 */
final class SeedContext
{
    /**
     * @param Closure(iterable<mixed>):int|null $caller
     */
    public function __construct(
        private readonly Connection $connection,
        private ?Closure $caller,
    ) {}

    /**
     * Execute additional seed definitions in the current seed transaction.
     *
     * @param iterable<mixed> $seeders
     * @return int number of executed child seeders
     * @throws \LogicException
     */
    public function call(iterable $seeders): int
    {
        if ($this->caller === null) {
            throw new \LogicException('Seed execution context is not active.');
        }

        return ($this->caller)($seeders);
    }

    /** @internal End the runner-owned execution scope and release the callback. */
    public function close(): void
    {
        $this->caller = null;
    }

    public function connection(): Connection
    {
        return $this->connection;
    }
}
