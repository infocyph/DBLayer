<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Query\Core;

use RuntimeException;

/** @internal Return a native result to the caller without saving it in the cache. */
final class UncacheableQueryResult extends RuntimeException
{
    /** @param list<array<string,mixed>> $rows */
    public function __construct(public readonly array $rows)
    {
        parent::__construct('Query fetch mode changed during cache population.');
    }
}
