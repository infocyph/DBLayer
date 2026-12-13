<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection;

use Infocyph\DBLayer\Exceptions\ConnectionException;
use PDO;
use stdClass;

/**
 * Identity of a deferred structured locking read, not a native transaction sentinel.
 *
 * @internal
 */
final class LockingReadScope
{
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
}
