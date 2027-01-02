<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection;

use Infocyph\DBLayer\Exceptions\ConnectionException;
use PDO;
use PDOStatement;
use stdClass;
use Throwable;

/**
 * Identity of a deferred structured locking read, not a native transaction sentinel.
 *
 * @internal
 */
final class LockingReadScope
{
    /** @var PDOStatement<mixed>|null */
    private ?PDOStatement $statement = null;

    public function __construct(
        private ?PDO $writer,
        private readonly ?stdClass $frame,
    ) {}

    /** @throws ConnectionException */
    public function assertCurrent(?PDO $writer, ?stdClass $frame): void
    {
        if (!$this->matches($writer, $frame)) {
            throw ConnectionException::invalidConfiguration('Locking read lost its original writer or managed transaction frame.');
        }
    }

    /** @throws ConnectionException */
    public function assertSelected(PDO $selected, ?PDO $writer, ?stdClass $frame): void
    {
        $this->assertCurrent($selected, $frame);
        $this->assertCurrent($writer, $frame);
    }

    public function closeRetainedStatement(): void
    {
        try {
            $this->statement?->closeCursor();
        } catch (Throwable) {
            // Preserve the primary execution or ownership failure.
        } finally {
            $this->releaseStatement();
        }
    }

    public function matches(?PDO $writer, ?stdClass $frame): bool
    {
        return $frame === $this->frame && ($this->writer === null || $writer === $this->writer);
    }

    /** @throws ConnectionException */
    public function pin(PDO $writer, ?stdClass $frame): void
    {
        $this->assertCurrent($writer, $frame);
        $this->writer = $writer;
    }

    public function releaseStatement(): void
    {
        $this->statement = null;
    }

    /** @param PDOStatement<mixed> $statement */
    public function retainStatement(PDOStatement $statement): void
    {
        $this->statement = $statement;
    }
}
