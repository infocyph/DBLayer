<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection;

use Infocyph\DBLayer\Exceptions\ConnectionException;
use PDO;
use PDOException;
use WeakMap;

/** @internal */
final readonly class PoolSessionBaseline
{
    /** @var WeakMap<PDO,array<int,mixed>> */
    private WeakMap $identities;

    public function __construct()
    {
        $this->identities = new WeakMap();
    }

    /** @throws ConnectionException */
    public static function assertConfiguration(#[\SensitiveParameter] ConnectionConfig $config): void
    {
        foreach ([$config->toArray(), ...$config->getReadConfigs(), ...$config->getWriteConfigs()] as $endpoint) {
            self::assertNonpersistent($endpoint);
        }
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
     * @param array<string,mixed> $endpoint
     * @throws ConnectionException
     */
    private static function assertNonpersistent(#[\SensitiveParameter] array $endpoint): void
    {
        $options = $endpoint['options'] ?? [];
        if (!empty($endpoint['persistent'])) {
            throw ConnectionException::invalidConfiguration('DBLayer pools cannot use native persistent PDO connections.');
        }
        if (!is_array($options)) {
            return;
        }
        foreach (array_keys($options) as $key) {
            if ((is_int($key) || ctype_digit($key)) && (int) $key === PDO::ATTR_PERSISTENT && !in_array($options[$key], [false, 0, '0'], true)) {
                throw ConnectionException::invalidConfiguration('DBLayer pools cannot use native persistent PDO connections.');
            }
        }
    }

    /**
     * @return array<int,mixed>
     * @throws PDOException
     */
    private static function snapshot(PDO $pdo, string $driver): array
    {
        $sql = match ($driver) {
            'mysql' => 'SELECT CONNECTION_ID(), DATABASE(), @@SESSION.autocommit, @@SESSION.transaction_isolation, @@SESSION.transaction_read_only, @@SESSION.sql_mode, @@SESSION.time_zone, @@SESSION.character_set_connection, @@SESSION.collation_connection',
            'mariadb' => "SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_type = 'TEMPORARY'), CONNECTION_ID(), DATABASE(), @@SESSION.autocommit, @@SESSION.tx_isolation, @@SESSION.tx_read_only, @@SESSION.sql_mode, @@SESSION.time_zone, @@SESSION.character_set_connection, @@SESSION.collation_connection",
            'pgsql' => "SELECT (SELECT COUNT(*) FROM pg_catalog.pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()) + (SELECT COUNT(*) FROM pg_catalog.pg_class WHERE relnamespace = pg_my_temp_schema()), pg_backend_pid(), current_database(), current_user, session_user, current_setting('search_path'), CAST(current_schemas(true) AS text), current_setting('default_transaction_isolation'), current_setting('default_transaction_read_only'), current_setting('default_transaction_deferrable'), current_setting('TimeZone'), current_setting('client_encoding'), current_setting('DateStyle'), current_setting('standard_conforming_strings')",
            'mssql' => 'SELECT @@SPID, DB_NAME(), SCHEMA_NAME(), SUSER_SNAME(), USER_NAME(), @@OPTIONS, transaction_isolation_level, CONVERT(varchar(256), CONTEXT_INFO(), 2) FROM sys.dm_exec_sessions WHERE session_id = @@SPID',
            'sqlite' => "SELECT (SELECT COUNT(*) FROM sqlite_temp_schema), (SELECT json_group_array(json_array(name, file)) FROM (SELECT name, file FROM pragma_database_list WHERE name <> 'temp' ORDER BY seq)), (SELECT query_only FROM pragma_query_only), (SELECT trusted_schema FROM pragma_trusted_schema), (SELECT read_uncommitted FROM pragma_read_uncommitted), (SELECT recursive_triggers FROM pragma_recursive_triggers)",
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
        if (in_array($driver, ['mariadb', 'pgsql', 'sqlite'], true) && !in_array($row[0] ?? null, [0, '0'], true)) {
            throw new PDOException('Pooled session retains temporary objects or advisory locks.');
        }

        return $row;
    }
}
