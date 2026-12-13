<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Driver\SQLite;

use Infocyph\DBLayer\Driver\AbstractPdoDriver;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Exceptions\QueryException;
use PDO;
use PDOException;
use WeakMap;

/**
 * SQLite driver.
 *
 * Supports file-based and in-memory databases.
 */
final class SQLiteDriver extends AbstractPdoDriver
{
    protected const array CAPABILITIES = parent::CAPABILITIES_SQLITE;

    protected const string COMPILER_CLASS = SQLiteCompiler::class;

    protected const array DRIVER_DEFAULTS = [
        'database' => ':memory:',
    ];

    protected const string DRIVER_NAME = 'sqlite';

    /** @var WeakMap<PDO,int>|null */
    private ?WeakMap $busyTimeouts = null;

    /**
     * @internal Restore connection-owned integrity invariants before reuse.
     * @throws PDOException
     */
    public static function restoreConstraintEnforcement(PDO $pdo): void
    {
        if ($pdo->exec('PRAGMA foreign_keys = ON') === false
            || $pdo->exec('PRAGMA ignore_check_constraints = OFF') === false) {
            throw new PDOException('Unable to initialize SQLite constraint enforcement.');
        }
        $statement = $pdo->query('SELECT foreign_keys, ignore_check_constraints FROM pragma_foreign_keys CROSS JOIN pragma_ignore_check_constraints');
        if ($statement === false) {
            throw new PDOException('Unable to verify SQLite constraint enforcement.');
        }

        try {
            $row = $statement->fetch(PDO::FETCH_NUM);
            if (!is_array($row) || !in_array($row[0] ?? null, [1, '1'], true)
                || !in_array($row[1] ?? null, [0, '0'], true)) {
                throw new PDOException('SQLite constraint enforcement is not active.');
            }
        } finally {
            $statement->closeCursor();
        }
    }

    #[\Override]
    public function applyStatementTimeout(PDO $pdo, int $timeoutMs): void
    {
        try {
            $baselines = $this->busyTimeouts ??= new WeakMap();
            $baseline = $baselines[$pdo] ?? null;
            if ($baseline === null) {
                $statement = $pdo->query('pragma busy_timeout');
                if ($statement === false) {
                    return;
                }
                $baseline = $statement->fetchColumn();
                $statement->closeCursor();
                if (!is_numeric($baseline)) {
                    return;
                }
                $baseline = max(0, (int) $baseline);
                $baselines[$pdo] = $baseline;
                if ($timeoutMs <= 0) {
                    return;
                }
            }

            $pdo->exec('pragma busy_timeout = ' . ($timeoutMs > 0 ? $timeoutMs : $baseline));
        } catch (PDOException) {
            // SQLite exposes lock-wait timeout only; DBLayer tracks execution budget.
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    #[\Override]
    public function compileExplain(
        string $sql,
        bool $analyze = false,
        bool $buffers = false,
        bool $verbose = false,
        ?string $serverVersion = null,
    ): string {
        unset($serverVersion);

        if ($analyze || $buffers || $verbose) {
            throw QueryException::invalidParameter(
                'explain',
                'SQLite supports query-plan inspection only; analyze, buffers, and verbose must be false.',
            );
        }

        return 'EXPLAIN QUERY PLAN ' . $sql;
    }

    /**
     * @param array<string,mixed> $config
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \LogicException
     */
    #[\Override]
    public function validateConfig(#[\SensitiveParameter] array $config): void
    {
        $driver = $this->getName();
        $database = $config['database'] ?? null;

        if (!is_string($database) || $database === '') {
            throw ConnectionException::invalidConfiguration(
                $driver,
            );
        }

        $this->rejectUnsupportedSettings(
            $config,
            $driver,
            [
                'host',
                'port',
                'username',
                'password',
                'charset',
                'collation',
                'schema',
                'schema_startup',
                'unix_socket',
                'sslmode',
                'ssl_ca',
                'ssl_cert',
                'ssl_key',
                'ssl_verify_server_cert',
                'read_session_read_only',
            ],
        );

        self::transactionModeOptions($config);

        $security = $config['security'] ?? [];
        if (is_array($security) && ($security['require_tls'] ?? null) !== null) {
            throw ConnectionException::invalidConfiguration(
                "Security config key 'require_tls' is not supported by driver 'sqlite'.",
            );
        }

        // Optional: guard against accidentally passing a directory.
        if ($database !== ':memory:' && str_ends_with($database, DIRECTORY_SEPARATOR)) {
            throw ConnectionException::invalidConfiguration(
                $driver,
            );
        }
    }

    /**
     * @param array<int,mixed> $options
     * @param array<string,mixed> $config
     * @return array<int,mixed>
     * @throws ConnectionException
     */
    #[\Override]
    protected function applyDerivedOptions(#[\SensitiveParameter] array $options, #[\SensitiveParameter] array $config): array
    {
        return self::transactionModeOptions($config) + parent::applyDerivedOptions($options, $config);
    }

    /**
     * Build the PDO DSN for SQLite.
     *
     * @param array<string,mixed> $config
     */
    #[\Override]
    protected function buildDsn(#[\SensitiveParameter] array $config, bool $readOnly): string
    {
        $database = $this->stringOrDefault($config['database'] ?? null, ':memory:');

        if ($database === ':memory:') {
            return 'sqlite::memory:';
        }

        // Keep a stable DSN target for both read and write handles.
        // Using "sqlite:<path>?mode=ro" is not portable across runtimes and
        // may resolve to a different file target, causing schema drift.
        unset($readOnly);

        return 'sqlite:' . $database;
    }

    /** @throws PDOException */
    #[\Override]
    protected function initializePdo(PDO $pdo): void
    {
        self::restoreConstraintEnforcement($pdo);
    }

    /**
     * @param array<string,mixed> $config
     * @return array<int,int>
     * @throws ConnectionException
     */
    private static function transactionModeOptions(array $config): array
    {
        if (!array_key_exists('transaction_mode', $config)) {
            return [];
        }
        $mode = $config['transaction_mode'];
        if (!is_string($mode) || !in_array($mode, ['deferred', 'immediate', 'exclusive'], true)) {
            throw ConnectionException::invalidConfiguration('SQLite transaction_mode must be deferred, immediate or exclusive.');
        }
        if (!defined(\Pdo\Sqlite::class . '::ATTR_TRANSACTION_MODE')) {
            if ($mode === 'deferred') {
                return [];
            }

            throw ConnectionException::invalidConfiguration('SQLite immediate/exclusive transaction_mode requires PHP 8.5 or newer.');
        }
        return [
            self::nativeTransactionConstant('ATTR_TRANSACTION_MODE') => self::nativeTransactionConstant('TRANSACTION_MODE_' . strtoupper($mode)),
        ];
    }

    /** @throws ConnectionException */
    private static function nativeTransactionConstant(string $name): int
    {
        $value = constant(\Pdo\Sqlite::class . '::' . $name);
        if (!is_int($value)) {
            throw ConnectionException::invalidConfiguration('SQLite native transaction mode attributes are unavailable.');
        }

        return $value;
    }
}
