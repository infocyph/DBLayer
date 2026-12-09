<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection;

use Infocyph\DBLayer\Exceptions\ConnectionException;

final class QueryRuntimePolicy
{
    /**
     * @param null|callable():bool $checker
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public static function assertNotCancelled(?callable $checker): void
    {
        if ($checker !== null && $checker()) {
            throw ConnectionException::queryCancelled();
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public static function assertWithinDeadline(?float $deadlineAt, float $startedAt): void
    {
        if ($deadlineAt === null) {
            return;
        }

        $now = microtime(true);
        if ($now > $deadlineAt) {
            throw ConnectionException::queryTimeout($now - $startedAt);
        }
    }
}
