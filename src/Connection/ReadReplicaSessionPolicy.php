<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection;

use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Support\ArrayNormalizer;
use PDO;
use PDOException;

final class ReadReplicaSessionPolicy
{
    /**
     * @throws ConnectionException
     * @throws PDOException
     */
    public static function apply(string $driver, ?PDO $pdo, bool $enforceReadOnly = false): void
    {
        if ($pdo === null || ($driver !== 'sqlite' && !$enforceReadOnly)) {
            return;
        }
        [$set, $verify] = match ($driver) {
            'sqlite' => ['PRAGMA query_only = ON', 'PRAGMA query_only'],
            'pgsql' => ['SET default_transaction_read_only = ON', 'SHOW default_transaction_read_only'],
            'mysql' => ['SET SESSION TRANSACTION READ ONLY', 'SELECT @@SESSION.transaction_read_only'],
            'mariadb' => ['SET SESSION TRANSACTION READ ONLY', 'SELECT @@SESSION.tx_read_only'],
            default => throw ConnectionException::invalidConfiguration('This driver cannot verify a read-only replica session.'),
        };
        if ($pdo->exec($set) === false || !self::enabled(self::scalar($pdo, $verify))) {
            throw ConnectionException::invalidConfiguration('Cannot verify the requested read-only replica session.');
        }
    }

    /**
     * @internal
     * @throws ConnectionException|PDOException
     */
    public static function assertLag(PDO $pdo, string $driver, float $limit): void
    {
        $lag = match ($driver) {
            'mysql', 'mariadb' => self::mysqlLag($pdo),
            'pgsql' => self::scalar($pdo, "SELECT CASE WHEN pg_is_in_recovery() AND EXISTS (SELECT 1 FROM pg_stat_wal_receiver WHERE status = 'streaming') THEN EXTRACT(EPOCH FROM (clock_timestamp() - pg_last_xact_replay_timestamp())) END"),
            default => null,
        };
        if (!is_numeric($lag) || (float) $lag < 0 || (float) $lag > $limit) {
            throw ConnectionException::invalidConfiguration('Replica lag exceeds the configured limit or is unavailable.');
        }
    }

    /**
     * @internal
     * @param array<string,mixed> $config
     * @throws ConnectionException
     */
    public static function assertOptions(array $config, string $driver): void
    {
        $strategy = $config['write_strategy'] ?? 'random';
        $roles = $config['validate_endpoint_roles'] ?? false;
        $lag = $config['read_max_lag_seconds'] ?? null;
        if (!in_array($strategy, ['random', 'primary_only', 'ordered'], true) || !is_bool($roles)) {
            throw ConnectionException::invalidConfiguration('Invalid writer strategy or native role validation flag.');
        }
        if (($roles || $strategy === 'ordered') && $driver === 'sqlite') {
            throw ConnectionException::invalidConfiguration('SQLite has no native endpoint role validation.');
        }
        if ($lag !== null && ((!is_int($lag) && !is_float($lag)) || !is_finite((float) $lag) || $lag < 0
            || !in_array($driver, ['mysql', 'mariadb', 'pgsql'], true))) {
            throw ConnectionException::invalidConfiguration('Replica lag requires a supported driver and a finite non-negative limit.');
        }
    }

    /**
     * @internal
     * @throws ConnectionException|PDOException
     */
    public static function assertRole(PDO $pdo, string $driver, bool $writer): void
    {
        $sql = match ($driver) {
            'mysql', 'mariadb' => 'SELECT @@GLOBAL.read_only',
            'pgsql' => 'SELECT pg_is_in_recovery()',
            'mssql' => "SELECT CASE DATABASEPROPERTYEX(DB_NAME(), 'Updateability') WHEN 'READ_ONLY' THEN 1 WHEN 'READ_WRITE' THEN 0 END",
            default => throw ConnectionException::invalidConfiguration('Native endpoint roles are unavailable on this driver.'),
        };
        $readOnly = self::scalar($pdo, $sql);
        $valid = $writer ? in_array($readOnly, [false, 0, '0', 'f'], true) : self::enabled($readOnly);
        if (!$valid) {
            throw ConnectionException::invalidConfiguration('Database endpoint does not have the configured native role.');
        }
    }

    /**
     * @internal
     * @throws PDOException
     */
    public static function atPostgresPosition(PDO $replica, string $position): bool
    {
        if (preg_match('/^([0-9]{1,20}):([0-9A-Fa-f]{8}):([0-9A-Fa-f]{1,8}\/[0-9A-Fa-f]{1,8})$/D', $position, $parts) !== 1) {
            return false;
        }
        $statement = $replica->prepare(<<<'SQL'
            SELECT system_identifier::text = ? AND CASE WHEN pg_is_in_recovery() THEN
                pg_last_wal_replay_lsn() >= CAST(? AS pg_lsn)
                AND EXISTS (SELECT 1 FROM pg_stat_wal_receiver WHERE status = 'streaming'
                    AND lpad(to_hex(received_tli), 8, '0') = lower(?))
            ELSE pg_current_wal_insert_lsn() >= CAST(? AS pg_lsn)
                AND lower(left(pg_walfile_name(pg_current_wal_insert_lsn()), 8)) = lower(?)
            END FROM pg_control_system()
            SQL);
        if ($statement === false || !$statement->execute([$parts[1], $parts[3], $parts[2], $parts[3], $parts[2]])) {
            return false;
        }

        try {
            return self::enabled($statement->fetchColumn());
        } finally {
            $statement->closeCursor();
        }
    }

    /**
     * @internal
     * @throws ConnectionException|PDOException
     */
    public static function postgresPosition(PDO $writer): string
    {
        $position = self::scalar($writer, "SELECT system_identifier::text || ':' || left(pg_walfile_name(lsn), 8) || ':' || lsn::text FROM pg_control_system() CROSS JOIN (SELECT pg_current_wal_insert_lsn() AS lsn) AS current_wal");
        if (!is_string($position)) {
            throw ConnectionException::invalidConfiguration('Cannot read the primary WAL position.');
        }

        return $position;
    }

    private static function enabled(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'on'], true);
    }

    /** @throws PDOException */
    private static function mysqlLag(PDO $pdo): mixed
    {
        $statement = $pdo->query('SHOW REPLICA STATUS');
        if ($statement === false) {
            return null;
        }

        try {
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } finally {
            $statement->closeCursor();
        }
        $row = ArrayNormalizer::stringKeyArray($rows[0] ?? null);
        if (count($rows) !== 1 || ($row['Replica_IO_Running'] ?? $row['Slave_IO_Running'] ?? null) !== 'Yes'
            || ($row['Replica_SQL_Running'] ?? $row['Slave_SQL_Running'] ?? null) !== 'Yes') {
            return null;
        }

        return $row['Seconds_Behind_Source'] ?? $row['Seconds_Behind_Master'] ?? null;
    }

    /** @throws PDOException */
    private static function scalar(PDO $pdo, string $sql): mixed
    {
        $statement = $pdo->query($sql);
        if ($statement === false) {
            throw new PDOException('Cannot inspect the native replica session.');
        }

        try {
            $row = $statement->fetch(PDO::FETCH_NUM);

            return $row === false ? null : ($row[0] ?? null);
        } finally {
            $statement->closeCursor();
        }
    }
}
