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
    public static function assertWriter(Connection $connection, PDO $writer, \stdClass $token): void
    {
        if (!$connection->isConnected() || $connection->getPdo() !== $writer || !$writer->inTransaction() || $connection->managedTransactionToken() !== $token) {
            throw SchemaException::invalid('Guarded schema change lost its transaction writer.');
        }
    }

    /**
     * @param callable(PDO,\stdClass):void $operation
     * @throws Throwable
     */
    public static function execute(Connection $connection, callable $operation): void
    {
        $originalLevel = $connection->managedTransactionLevel();
        if ($originalLevel === 0 && $connection->hasActiveNativeTransaction()) {
            throw SchemaException::invalid('Guarded schema changes require a managed transaction.');
        }
        $writer = $connection->getPdo();
        $token = null;

        try {
            $token = $connection->beginOwnedTransaction();
            self::assertWriter($connection, $writer, $token);
            $operation($writer, $token);
            self::assertWriter($connection, $writer, $token);
            $connection->commitTransaction();
        } catch (Throwable $primary) {
            try {
                self::rollbackOwnedLevel($connection, $writer, $originalLevel, $token);
            } catch (Throwable $cleanup) {
                throw MigrationException::cleanupAlsoFailed($primary, $cleanup);
            }

            throw $primary;
        }
    }

    /** @throws Throwable */
    private static function rollbackOwnedLevel(Connection $connection, PDO $writer, int $originalLevel, ?\stdClass $token): void
    {
        $level = $connection->managedTransactionLevel();
        if ($token === null || $level === $originalLevel) {
            return;
        }
        if ($level !== $originalLevel + 1) {
            throw SchemaException::invalid('Guarded schema change lost transaction level ownership.');
        }
        self::assertWriter($connection, $writer, $token);
        $connection->rollbackTransaction();
    }
}
