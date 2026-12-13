<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection;

use Infocyph\DBLayer\Exceptions\ConnectionException;
use PDO;
use stdClass;

/** @internal */
final readonly class AtomicClaimScope
{
    private bool $nativeTransaction;

    public function __construct(private PDO $writer, private ?stdClass $frame)
    {
        $this->nativeTransaction = $writer->inTransaction();
    }

    /** @throws ConnectionException */
    public function assertCurrent(PDO $selected, ?PDO $writer, ?stdClass $frame): void
    {
        if ($selected !== $this->writer || $writer !== $this->writer || $frame !== $this->frame
            || $selected->inTransaction() !== $this->nativeTransaction) {
            throw ConnectionException::invalidConfiguration('Atomic claim lost its original writer or transaction ownership.');
        }
    }
}
