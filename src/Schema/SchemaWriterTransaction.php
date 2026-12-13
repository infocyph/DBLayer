<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\MigrationException;
use Infocyph\DBLayer\Exceptions\SchemaException;
use PDO;
use Throwable;

/** @internal */
final class SchemaWriterTransaction
{
    /** @throws Throwable */
    public static function assertWriter(Connection $connection, PDO $writer): void
    {
        if (!$connection->isConnected() || $connection->getPdo() !== $writer || !$writer->inTransaction()) {
            throw SchemaException::invalid('Guarded schema change lost its transaction writer.');
        }
    }

    /**
     * @param callable(PDO):void $operation
     * @throws Throwable
     */
    public static function execute(Connection $connection, callable $operation): void
    {
        $originalLevel = $connection->managedTransactionLevel();
        if ($originalLevel === 0 && $connection->hasActiveNativeTransaction()) {
            throw SchemaException::invalid('Guarded schema changes require a managed transaction.');
        }
        $writer = $connection->getPdo();

        try {
            $connection->begin();
            self::assertWriter($connection, $writer);
            $operation($writer);
            self::assertWriter($connection, $writer);
            $connection->commitTransaction();
        } catch (Throwable $primary) {
            try {
                self::rollbackOwnedLevel($connection, $writer, $originalLevel);
            } catch (Throwable $cleanup) {
                throw MigrationException::cleanupAlsoFailed($primary, $cleanup);
            }

            throw $primary;
        }
    }

    /** @throws Throwable */
    private static function rollbackOwnedLevel(Connection $connection, PDO $writer, int $originalLevel): void
    {
        $level = $connection->managedTransactionLevel();
        if ($level === $originalLevel) {
            return;
        }
        if ($level !== $originalLevel + 1) {
            throw SchemaException::invalid('Guarded schema change lost transaction level ownership.');
        }
        self::assertWriter($connection, $writer);
        $connection->rollbackTransaction();
    }
}
