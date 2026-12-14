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
     * @param array<int,array{type:string,name:string,to?:string}> $targets
     * @param Closure(PDO,array{type:string,name:string,to?:string}):(string|array{sql:string,assertOwner:Closure():void}|null) $guard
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
     * @param array<int,array{type:string,name:string,to?:string}> $targets
     * @param Closure(PDO,array{type:string,name:string,to?:string}):(string|array{sql:string,assertOwner:Closure():void}|null) $guard
     * @throws Throwable
     */
    private static function executeStatements(Connection $connection, PDO $writer, \stdClass $token, array $statements, array $targets, Closure $guard): void
    {
        foreach ($statements as $index => $statement) {
            self::assertWriter($connection, $writer, $token);
            $guarded = null;
            if (isset($targets[$index])) {
                $guarded = $guard($writer, $targets[$index]);
                self::assertWriter($connection, $writer, $token);
            }
            $connection->executePinnedSchemaStatement(
                is_array($guarded) ? $guarded['sql'] : ($guarded ?? $statement),
                $writer,
                is_array($guarded) ? $guarded['assertOwner'] : null,
            );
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
