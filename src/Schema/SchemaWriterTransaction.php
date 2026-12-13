<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Closure;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\MigrationException;
use Infocyph\DBLayer\Exceptions\SchemaException;
use PDO;
use Throwable;

/** @internal */
final class SchemaWriterTransaction
{
    /**
     * @param non-empty-list<string> $statements
     * @param array<int,array{type:string,name:string}> $targets
     * @param Closure(PDO,array{type:string,name:string}):?string $guard A replacement statement, or null to retain the compiled statement.
     * @param (Closure(PDO):void)|null $prepare
     * @throws Throwable
     */
    public static function execute(
        Connection $connection,
        array $statements,
        array $targets,
        Closure $guard,
        ?Closure $prepare = null,
    ): void {
        $originalLevel = $connection->managedTransactionLevel();
        if ($originalLevel === 0 && $connection->hasActiveNativeTransaction()) {
            throw SchemaException::invalid('Guarded schema changes require a managed transaction.');
        }
        $writer = $connection->getPdo();
        $token = null;

        try {
            $token = $connection->beginOwnedTransaction();
            self::assertWriter($connection, $writer, $token);
            $prepare?->__invoke($writer);
            self::executeStatements($connection, $writer, $token, $statements, $targets, $guard);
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
    private static function assertWriter(Connection $connection, PDO $writer, \stdClass $token): void
    {
        if (!$connection->isConnected() || $connection->getPdo() !== $writer || !$writer->inTransaction() || $connection->managedTransactionToken() !== $token) {
            throw SchemaException::invalid('Guarded schema change lost its transaction writer.');
        }
    }

    /**
     * @param non-empty-list<string> $statements
     * @param array<int,array{type:string,name:string}> $targets
     * @param Closure(PDO,array{type:string,name:string}):?string $guard
     * @throws Throwable
     */
    private static function executeStatements(Connection $connection, PDO $writer, \stdClass $token, array $statements, array $targets, Closure $guard): void
    {
        foreach ($statements as $index => $statement) {
            self::assertWriter($connection, $writer, $token);
            if (isset($targets[$index])) {
                $statement = $guard($writer, $targets[$index]) ?? $statement;
                self::assertWriter($connection, $writer, $token);
            }
            $connection->executePinnedSchemaStatement($statement, $writer);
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
