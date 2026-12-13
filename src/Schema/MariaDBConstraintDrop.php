<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Dialect\MariaDBSchemaDialect;
use PDO;

/** @internal */
final class MariaDBConstraintDrop
{
    /** @throws SchemaException */
    public static function database(PDO $writer): string
    {
        $rows = self::rows($writer, 'SELECT DATABASE()');
        $database = $rows[0][0] ?? null;
        if (!is_string($database)) {
            throw SchemaException::invalid('MariaDB guarded CHECK removal requires a selected database.');
        }
        Blueprint::assertUnqualifiedIdentifier($database);

        return $database;
    }

    /**
     * The private nonpersistent session must never be returned to a pool.
     * It is discarded on every exit, including native failure.
     *
     * @throws SchemaException
     */
    public static function execute(PDO $writer, PDO $isolated, string $namespace, string $table, string $name, string $sql): int
    {
        self::assertPermanentSource($writer, $namespace, $table);
        self::prepareLockSession($writer, $isolated);
        self::assertPermanentSource($isolated, $namespace, $table);
        $identity = new MariaDBSchemaDialect()->wrap($namespace . '.' . $table);
        self::statement($isolated, 'LOCK TABLES ' . $identity . ' WRITE');
        self::assertPermanentSource($isolated, $namespace, $table);
        self::assertCheck($isolated, $namespace, $table, $name);

        return self::statement($isolated, $sql);
    }

    /** @throws SchemaException */
    private static function assertCheck(PDO $pdo, string $namespace, string $table, string $name): void
    {
        $rows = self::rows(
            $pdo,
            'SELECT constraint_type FROM information_schema.table_constraints WHERE BINARY table_schema = BINARY ? AND BINARY table_name = BINARY ? AND LOWER(constraint_name) = LOWER(?)',
            [$namespace, $table, $name],
        );
        if ($rows !== [['CHECK']]) {
            throw SchemaException::invalid('MariaDB constraint name is missing, ambiguous or belongs to another kind: ' . $name);
        }
    }

    /** @throws SchemaException */
    private static function assertPermanentSource(PDO $pdo, string $namespace, string $table): void
    {
        $rows = self::rows(
            $pdo,
            'SELECT table_type, engine FROM information_schema.tables WHERE LOWER(table_schema) = LOWER(?) AND LOWER(table_name) = LOWER(?)',
            [$namespace, $table],
        );
        if ($rows !== [['BASE TABLE', 'InnoDB']]) {
            throw SchemaException::invalid('MariaDB guarded CHECK removal requires an unambiguous permanent InnoDB table.');
        }
        $identity = new MariaDBSchemaDialect()->wrap($namespace . '.' . $table);
        $definition = self::rows($pdo, 'SHOW CREATE TABLE ' . $identity)[0][1] ?? null;
        if (!is_string($definition) || !str_starts_with($definition, 'CREATE TABLE ')) {
            throw SchemaException::invalid('MariaDB guarded CHECK removal cannot target temporary tables or views.');
        }
    }

    /** @throws SchemaException */
    private static function prepareLockSession(PDO $writer, PDO $isolated): void
    {
        $timeout = self::rows($writer, 'SELECT @@SESSION.lock_wait_timeout')[0][0] ?? null;
        if (!is_int($timeout) && !(is_string($timeout) && ctype_digit($timeout))) {
            throw SchemaException::invalid('Cannot resolve MariaDB metadata lock timeout.');
        }
        $enabled = self::rows($isolated, 'SELECT @@SESSION.innodb_table_locks')[0][0] ?? null;
        if (!in_array($enabled, [1, '1'], true)) {
            throw SchemaException::invalid('MariaDB guarded CHECK removal requires InnoDB table locking.');
        }
        self::statement($isolated, sprintf('SET SESSION lock_wait_timeout = %d', (int) $timeout));
        self::statement($isolated, 'SET SESSION autocommit = 0');
    }

    /**
     * @param list<string> $bindings
     * @return list<array<int,mixed>>
     * @throws SchemaException
     */
    private static function rows(PDO $pdo, string $sql, array $bindings = []): array
    {
        $statement = $pdo->prepare($sql);
        if ($statement === false) {
            throw SchemaException::invalid('Cannot prepare MariaDB guarded schema query.');
        }

        try {
            if (!$statement->execute($bindings)) {
                throw SchemaException::invalid('Cannot execute MariaDB guarded schema query.');
            }
            /** @var list<array<int,mixed>> $rows */
            $rows = $statement->fetchAll(PDO::FETCH_NUM);

            return $rows;
        } finally {
            $statement->closeCursor();
        }
    }

    /** @throws SchemaException */
    private static function statement(PDO $pdo, string $sql): int
    {
        $result = $pdo->exec($sql);
        if ($result === false) {
            throw SchemaException::invalid('MariaDB guarded schema statement failed.');
        }

        return $result;
    }
}
