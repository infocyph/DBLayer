<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\SchemaException;
use PDO;

/**
 * Original enforcement state of the physical writer used for a bulk reset.
 *
 * @internal
 */
final readonly class SchemaResetSession
{
    private function __construct(private PDO $pdo, private string $driver, private ?bool $foreignKeys) {}

    /** @throws \Throwable */
    public static function capture(Connection $connection): self
    {
        $pdo = $connection->getPdo();
        if ($connection->managedTransactionLevel() > 0 || $pdo->inTransaction()) {
            throw SchemaException::invalid('Bulk schema reset cannot run inside an active transaction.');
        }
        $driver = $connection->getDriverName();
        $state = self::readForeignKeys($pdo, $driver);

        return new self($pdo, $driver, $state);
    }

    /** @throws \Throwable */
    public function assertPinned(Connection $connection): void
    {
        if (!$connection->isConnected() || $connection->getPdo() !== $this->pdo) {
            throw SchemaException::invalid('Bulk schema reset writer changed during execution.');
        }
    }

    /** @throws SchemaException */
    public function assertPreparation(): void
    {
        if ($this->foreignKeys !== null && self::readForeignKeys($this->pdo, $this->driver) !== false) {
            throw SchemaException::invalid('Bulk schema reset did not disable foreign key checks.');
        }
    }

    /** @throws \Throwable */
    public function execute(Connection $connection, string $sql): void
    {
        $connection->executePinnedSchemaStatement($sql, $this->pdo);
        $this->assertPinned($connection);
    }

    /** @throws SchemaException */
    public function restore(): void
    {
        if ($this->foreignKeys === null) {
            return;
        }
        $sql = $this->driver === 'sqlite'
            ? 'PRAGMA foreign_keys = ' . ($this->foreignKeys ? 'ON' : 'OFF')
            : 'SET SESSION foreign_key_checks = ' . (int) $this->foreignKeys;
        if ($this->pdo->exec($sql) === false || self::readForeignKeys($this->pdo, $this->driver) !== $this->foreignKeys) {
            throw SchemaException::invalid('Bulk schema reset could not restore original foreign key checks.');
        }
    }

    public function writer(): PDO
    {
        return $this->pdo;
    }

    /** @throws SchemaException */
    private static function readForeignKeys(PDO $pdo, string $driver): ?bool
    {
        $sql = match ($driver) {
            'sqlite' => 'PRAGMA foreign_keys',
            'mysql', 'mariadb' => 'SELECT @@SESSION.foreign_key_checks',
            default => null,
        };
        if ($sql === null) {
            return null;
        }
        $statement = $pdo->query($sql);
        if ($statement === false) {
            throw SchemaException::invalid('Cannot read original foreign key checks.');
        }

        try {
            $value = $statement->fetchColumn();
            if (!in_array($value, [0, 1, '0', '1'], true)) {
                throw SchemaException::invalid('Invalid foreign key checks state.');
            }

            return $value === 1 || $value === '1';
        } finally {
            $statement->closeCursor();
        }
    }
}
