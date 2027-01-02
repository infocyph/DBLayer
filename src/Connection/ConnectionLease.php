<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection;

use Infocyph\DBLayer\Exceptions\ConnectionException;

/**
 * Exclusive ownership token for one PoolManager checkout.
 *
 * A lease owns one logical Connection for the lifetime of its checkout.
 */
final class ConnectionLease
{
    private bool $released = false;

    /** @internal Created by PoolManager only. */
    public function __construct(
        private readonly PoolManager $manager,
        private readonly Connection $connection,
        private readonly string $name,
        private readonly int $token,
    ) {}

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public function connection(): Connection
    {
        if ($this->released) {
            throw ConnectionException::invalidConfiguration('Cannot access a released connection lease.');
        }

        return $this->connection;
    }

    public function isReleased(): bool
    {
        return $this->released;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    public function release(): void
    {
        if ($this->released) {
            throw ConnectionException::invalidConfiguration('Connection lease has already been released.');
        }

        $this->released = true;
        $this->manager->releaseLease($this->connection, $this->name, $this->token);
    }
}
