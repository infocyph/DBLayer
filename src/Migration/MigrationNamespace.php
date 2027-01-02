<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Migration;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\MigrationException;
use PDO;
use Throwable;

/** @internal */
final readonly class MigrationNamespace
{
    private const string SQLITE_DATABASES = "SELECT name AS database_name, file AS database_file FROM pragma_database_list WHERE name <> 'temp' ORDER BY seq";

    /** @param array<string,mixed> $identity */
    private function __construct(private string $sql, private array $identity) {}

    /** @throws Throwable */
    public static function capture(Connection $connection, PDO $writer): self
    {
        $sql = match ($connection->getDriverName()) {
            'pgsql' => "SELECT current_database() AS database_name, CAST(current_schemas(true) AS text) AS namespace_name, current_setting('search_path') AS search_path",
            'mysql', 'mariadb' => 'SELECT DATABASE() AS database_name',
            'mssql' => 'SELECT DB_NAME() AS database_name, SCHEMA_NAME() AS namespace_name',
            'sqlite' => self::SQLITE_DATABASES,
            default => throw new MigrationException('Cannot establish migration namespace ownership for this driver.'),
        };

        return new self($sql, self::read($connection, $writer, $sql));
    }

    /** @throws Throwable */
    public function assertAutocommit(Connection $connection, PDO $writer): void
    {
        $this->assertCurrent($connection, $writer);
        if ($connection->managedTransactionLevel() > 0 || $connection->hasActiveNativeTransaction()) {
            throw new MigrationException('Nontransactional migrations require an autocommit connection.');
        }
        $sql = match ($connection->getDriverName()) {
            'mysql', 'mariadb' => 'SELECT @@SESSION.autocommit',
            'mssql' => 'SELECT CASE WHEN (@@OPTIONS & 2) = 0 AND @@TRANCOUNT = 0 THEN 1 ELSE 0 END',
            default => null,
        };
        if ($sql !== null) {
            $flag = $writer->query($sql);
            if ($flag === false) {
                throw new MigrationException('Cannot read native migration autocommit.');
            }

            try {
                $enabled = $flag->fetchColumn();
            } finally {
                $flag->closeCursor();
            }
            if (!in_array($enabled, [1, '1'], true)) {
                throw new MigrationException('Nontransactional migrations require verified native autocommit.');
            }
        }
    }

    /** @throws Throwable */
    public function assertCurrent(Connection $connection, PDO $writer): void
    {
        if (self::read($connection, $writer, $this->sql) !== $this->identity) {
            throw new MigrationException('Migration lost its original session namespace; inspect the schema and ledger before recovery.');
        }
    }

    /**
     * @return array<string,mixed>
     * @throws Throwable
     */
    private static function read(Connection $connection, PDO $writer, string $sql): array
    {
        if (!$connection->isConnected() || $connection->getPdo() !== $writer) {
            throw new MigrationException('Migration lost its original physical writer; inspect the ledger before recovery.');
        }
        // Identity probes must not dispatch query observers between proof and use.
        $statement = $writer->query($sql);
        if ($statement === false) {
            throw new MigrationException('Cannot read the active migration namespace.');
        }

        try {
            /** @var list<array<string,mixed>> $rows */
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } finally {
            $statement->closeCursor();
        }
        if ($sql === self::SQLITE_DATABASES) {
            return self::sqliteIdentity($rows);
        }
        if (count($rows) !== 1 || !is_string($rows[0]['database_name'] ?? null)
            || !array_all($rows[0], static fn(mixed $value): bool => is_string($value) && $value !== '')) {
            throw new MigrationException('Cannot verify the active migration namespace.');
        }

        return $rows[0];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array{databases:list<array<string,mixed>>}
     * @throws MigrationException
     */
    private static function sqliteIdentity(array $rows): array
    {
        if (($rows[0]['database_name'] ?? null) !== 'main'
            || !array_all($rows, static fn(array $row): bool => is_string($row['database_name'] ?? null) && is_string($row['database_file'] ?? null))) {
            throw new MigrationException('Cannot verify SQLite migration database attachments.');
        }

        return ['databases' => $rows];
    }
}
