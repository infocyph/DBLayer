<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Migration;

use Infocyph\DBLayer\Exceptions\MigrationException;

/**
 * Reserve disjoint negative ranges in the signed INTEGER migration ledger.
 *
 * @internal
 */
final class MigrationMarker
{
    private const int MAX_BATCH = 1_073_741_823;

    /**
     * @return array{operation:'apply'|'rollback'|null,intendedBatch:?int}
     */
    public static function decode(int $marker): array
    {
        if ($marker >= 0 || $marker < -2 * self::MAX_BATCH) {
            return ['operation' => null, 'intendedBatch' => null];
        }
        if ($marker < -self::MAX_BATCH) {
            return ['operation' => 'rollback', 'intendedBatch' => -$marker - self::MAX_BATCH];
        }

        return ['operation' => 'apply', 'intendedBatch' => -$marker];
    }

    /** @throws MigrationException */
    public static function encode(int $batch, bool $rollback = false): int
    {
        if ($batch < 1 || $batch > self::MAX_BATCH) {
            throw new MigrationException('Migration batch is outside the supported interruption marker range.');
        }

        return -($batch + ($rollback ? self::MAX_BATCH : 0));
    }
}
