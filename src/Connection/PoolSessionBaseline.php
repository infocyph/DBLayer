<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection;

use PDO;
use PDOException;
use WeakMap;

/** @internal */
final class PoolSessionBaseline
{
    /** @var WeakMap<PDO,array<int,mixed>> */
    private readonly WeakMap $identities;

    public function __construct()
    {
        $this->identities = new WeakMap();
    }

    /** @throws PDOException */
    public function assertReusable(PDO $pdo, string $driver): void
    {
        if ($pdo->inTransaction() || !isset($this->identities[$pdo]) || $this->identities[$pdo] !== self::snapshot($pdo, $driver)) {
            throw new PDOException('Pooled native session state has changed or is not verifiable.');
        }
    }

    /** @throws PDOException */
    public function remember(PDO $pdo, string $driver): void
    {
        $this->identities[$pdo] = self::snapshot($pdo, $driver);
    }

    /**
     * @return array<int,mixed>
     * @throws PDOException
     */
    private static function snapshot(PDO $pdo, string $driver): array
    {
        $sql = match ($driver) {
            'mysql' => 'SELECT DATABASE(), @@SESSION.autocommit, @@SESSION.transaction_isolation, @@SESSION.transaction_read_only, @@SESSION.sql_mode, @@SESSION.time_zone',
            'mariadb' => 'SELECT DATABASE(), @@SESSION.autocommit, @@SESSION.tx_isolation, @@SESSION.tx_read_only, @@SESSION.sql_mode, @@SESSION.time_zone',
            'pgsql' => "SELECT current_database(), current_user, session_user, current_setting('search_path'), CAST(current_schemas(true) AS text), current_setting('default_transaction_isolation'), current_setting('default_transaction_read_only'), current_setting('default_transaction_deferrable'), current_setting('TimeZone')",
            'mssql' => 'SELECT DB_NAME(), SCHEMA_NAME(), SUSER_SNAME(), USER_NAME(), @@OPTIONS, transaction_isolation_level FROM sys.dm_exec_sessions WHERE session_id = @@SPID',
            default => null,
        };
        if ($sql === null) {
            return [];
        }
        $statement = $pdo->query($sql);
        if ($statement === false) {
            throw new PDOException('Unable to inspect pooled native session state.');
        }

        try {
            $row = $statement->fetch(PDO::FETCH_NUM);
        } finally {
            $statement->closeCursor();
        }
        if ($row === false) {
            throw new PDOException('Unable to verify pooled native session state.');
        }

        return $row;
    }
}
