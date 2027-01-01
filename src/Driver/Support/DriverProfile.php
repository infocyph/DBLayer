<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Driver\Support;

use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Exceptions\DBException;
use Infocyph\DBLayer\Query\Core\QueryPayload;
use PDO;
use PDOException;
use Throwable;

final class DriverProfile
{
    /** @var array<string,list<string>> */
    private const array DEADLOCK_ERROR_CODES = ['mysql' => ['1213'], 'mariadb' => ['1213'], 'mssql' => ['1205']];

    /** @var array<string,list<string>> */
    private const array DEADLOCK_MESSAGE_HINTS = [
        'mysql' => ['deadlock found when trying to get lock', 'lock wait timeout exceeded; try restarting transaction', 'deadlock'],
        'mariadb' => ['deadlock'], 'pgsql' => ['deadlock detected', 'deadlock'], 'postgres' => ['deadlock detected', 'deadlock'],
        'sqlite' => ['database is locked', 'deadlock'], 'mssql' => ['deadlock victim', 'deadlocked on lock resources', 'deadlock'], 'default' => ['deadlock'],
    ];

    /** @var array<string,list<string>> */
    private const array DEADLOCK_SQLSTATES = ['mysql' => ['40001'], 'mariadb' => ['40001'], 'mssql' => ['40001'], 'pgsql' => ['40P01', '40001'], 'postgres' => ['40P01', '40001']];

    private const array LOCK_FAILURE_CODES = [
        'mysql' => [1205 => 'lock_timeout', 1213 => 'deadlock'],
        'mariadb' => [1205 => 'lock_timeout', 1213 => 'deadlock'],
        'mssql' => [1205 => 'deadlock', 1222 => 'lock_timeout'],
    ];

    private const array MYSQL_INTEGRITY_CODES = [1048 => 'not_null', 1062 => 'unique', 1451 => 'foreign_key', 1452 => 'foreign_key'];

    private const array NATIVE_CONSTRAINT_CODES = [
        'mysql' => ['23000' => self::MYSQL_INTEGRITY_CODES, 'HY000' => [3819 => 'check']],
        'mariadb' => ['23000' => self::MYSQL_INTEGRITY_CODES + [4025 => 'check']],
        'sqlite' => ['HY000' => [275 => 'check', 787 => 'foreign_key', 1299 => 'not_null', 1555 => 'unique', 2067 => 'unique', 2579 => 'unique']],
        'mssql' => ['23000' => [515 => 'not_null', 547 => 'foreign_key_or_check', 2601 => 'unique', 2627 => 'unique']],
    ];

    /** @var array<string,list<string>> */
    private const array RETRYABLE_TX_ERROR_CODES = ['mysql' => ['1213', '1205'], 'mariadb' => ['1213', '1205'], 'mssql' => ['1205', '1222'], 'sqlite' => ['5', '6']];

    /** @var array<string,list<string>> */
    private const array RETRYABLE_TX_MESSAGE_HINTS = [
        'mysql' => ['deadlock found when trying to get lock', 'lock wait timeout exceeded', 'serialization failure', 'try restarting transaction'],
        'mariadb' => ['deadlock', 'lock wait timeout exceeded', 'serialization failure'],
        'pgsql' => ['deadlock detected', 'could not serialize access', 'serialization failure'],
        'postgres' => ['deadlock detected', 'could not serialize access', 'serialization failure'],
        'postgresql' => ['deadlock detected', 'could not serialize access', 'serialization failure'],
        'sqlite' => ['database is locked', 'database is busy', 'sqlstate[hy000]: general error: 5', 'sqlstate[hy000]: general error: 6', 'sqlite_busy', 'sqlite_locked'],
        'mssql' => ['deadlock victim', 'deadlocked on lock resources', 'lock request time out period exceeded', 'serialization failure'],
        'default' => ['deadlock', 'serialization failure', 'could not serialize access', 'database is locked', 'database is busy'],
    ];

    /** @var array<string,list<string>> */
    private const array RETRYABLE_TX_SQLSTATES = ['mysql' => ['40001', '41000'], 'mariadb' => ['40001', '41000'], 'mssql' => ['40001'], 'pgsql' => ['40P01', '40001'], 'postgres' => ['40P01', '40001'], 'postgresql' => ['40P01', '40001']];

    private function __construct() {}

    /**
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    public static function applyConnectionDefaults(array $config): array
    {
        $driver = $config['driver'] ?? null;
        if (!is_string($driver) || $driver === '') {
            return $config;
        }

        try {
            return DriverRegistry::resolve($driver)->mergeDefaults($config);
        } catch (ConnectionException) {
            return $config;
        }
    }

    public static function causedByDeadlock(string $driver, Throwable $e): bool
    {
        return self::causedByDriverClassifier($driver, $e, self::DEADLOCK_MESSAGE_HINTS, self::DEADLOCK_SQLSTATES, self::DEADLOCK_ERROR_CODES);
    }

    public static function causedByRetryableTransactionError(string $driver, Throwable $e): bool
    {
        return self::causedByDriverClassifier($driver, $e, self::RETRYABLE_TX_MESSAGE_HINTS, self::RETRYABLE_TX_SQLSTATES, self::RETRYABLE_TX_ERROR_CODES);
    }

    public static function createSavepointSql(string $driver, string $savepoint): string
    {
        return strtolower($driver) === 'mssql' ? 'SAVE TRANSACTION ' . $savepoint : 'SAVEPOINT ' . $savepoint;
    }

    /**
     * Inspect the actual write-handle catalog. Schema migrations must be quiescent
     * during claims; these checks are not a concurrent-DDL synchronization protocol.
     * @throws \LogicException
     */
    public static function isNativeClaimTableEligible(PDO $pdo, string $driver, string $physicalTable, bool $anyUnique = false): bool
    {
        $parts = explode('.', QueryPayload::validatedIdentifier($physicalTable));
        if (count($parts) > 2) {
            return false;
        }

        [$sql, $bindings] = match ($driver) {
            'pgsql' => [
                "SELECT 1 FROM pg_catalog.pg_class c WHERE c.oid = pg_catalog.to_regclass(?) AND c.relkind = 'r' AND NOT c.relhasrules
                AND NOT c.relrowsecurity
                AND pg_catalog.current_setting('session_replication_role') = 'origin'
                AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_constraint k WHERE k.conrelid = c.oid AND k.contype IN ('c', 'f') AND NOT k.convalidated)
                AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_trigger t WHERE t.tgrelid = c.oid AND (NOT t.tgisinternal OR t.tgenabled NOT IN ('O', 'A')))"
                    . ($anyUnique ? ' AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_index i WHERE i.indrelid = c.oid AND i.indisexclusion)
                    AND EXISTS (SELECT 1 FROM pg_catalog.pg_index u WHERE u.indrelid = c.oid AND u.indisunique AND u.indisvalid AND u.indisready AND u.indimmediate)' : ''),
                [implode('.', array_map(static fn(string $part): string => '"' . $part . '"', $parts))],
            ],
            'sqlite' => self::sqliteClaimEligibilityQuery($parts, $anyUnique),
            default => ['', []],
        };
        if ($sql === '') {
            return false;
        }

        $statement = $pdo->prepare($sql);
        if ($statement === false) {
            return false;
        }

        try {
            return $statement->execute($bindings) && in_array($statement->fetchColumn(), [1, '1'], true);
        } finally {
            $statement->closeCursor();
        }
    }

    /**
     * Classify only structured metadata from the actual native PDO failure.
     */
    public static function isNativeUniqueFailure(string $driver, #[\SensitiveParameter] PDOException $failure): bool
    {
        return self::matchesNativeUniqueMetadata($driver, $failure->errorInfo[0] ?? null, $failure->errorInfo[1] ?? null);
    }

    /**
     * Whether structured metadata proves a unique violation, not its target identity.
     */
    public static function isNativeUniqueViolation(string $driver, ?string $state, ?int $code): bool
    {
        return self::nativeConstraintKind($driver, $state, $code) === 'unique';
    }

    /**
     * Classify native constraint failures only where the structured metadata proves the kind.
     * @internal
     * @phpstan-return 'unique'|'foreign_key'|'check'|'not_null'|'foreign_key_or_check'|null
     * @psalm-return 'unique'|'foreign_key'|'check'|'not_null'|'foreign_key_or_check'|null
     */
    public static function nativeConstraintKind(string $driver, ?string $state, ?int $code): ?string
    {
        if ($driver === 'pgsql') {
            return match ($state) {
                '23502' => 'not_null',
                '23503' => 'foreign_key',
                '23505' => 'unique',
                '23514' => 'check',
                default => null,
            };
        }

        if ($state === null || $code === null) {
            return null;
        }

        if ($driver === 'sqlite' && $state === '23000') {
            $state = 'HY000';
        }

        return self::NATIVE_CONSTRAINT_CODES[$driver][$state][$code] ?? null;
    }

    /**
     * Classify a native operational failure. The caller owns execution context
     * and determines whether the operation could have reached the server.
     * @internal
     */
    public static function nativeFailureKind(string $driver, ?string $state, ?int $code): ?string
    {
        return match (true) {
            in_array($state, ['08007', '40003'], true) => 'unknown_completion',
            $state !== null && str_starts_with($state, '08') => 'connection_failure',
            $driver === 'pgsql' && in_array($state, ['57P01', '57P02', '57P03'], true) => 'connection_failure',
            in_array($driver, ['mysql', 'mariadb'], true) && in_array($code, [2002, 2006, 2013], true) => 'connection_failure',
            $driver === 'pgsql' && $state === '40P01' => 'deadlock',
            $driver === 'pgsql' && $state === '57014' => 'cancelled_or_timeout',
            $driver === 'pgsql' && $state === '55P03' => 'lock_unavailable',
            $driver === 'mssql' && $state === 'HY008' => 'cancelled',
            $driver === 'mssql' && in_array($state, ['HYT00', 'HYT01'], true) => 'timeout',
            $code !== null && isset(self::LOCK_FAILURE_CODES[$driver][$code]) => self::LOCK_FAILURE_CODES[$driver][$code],
            $state === '40001' => 'serialization_failure',
            default => null,
        };
    }

    public static function releaseSavepointSql(string $driver, string $savepoint): ?string
    {
        return strtolower($driver) === 'mssql' ? null : 'RELEASE SAVEPOINT ' . $savepoint;
    }

    public static function rollbackToSavepointSql(string $driver, string $savepoint): string
    {
        return strtolower($driver) === 'mssql' ? 'ROLLBACK TRANSACTION ' . $savepoint : 'ROLLBACK TO SAVEPOINT ' . $savepoint;
    }

    /**
     * Version-aware support for the currently implemented INSERT and UPSERT projections.
     */
    public static function supportsNativeInsertReturning(string $driver, string $serverVersion, bool $upsert = false): bool
    {
        $minimum = match ($driver) {
            'pgsql' => $upsert ? '9.5.0' : '8.2.0',
            'mssql' => $upsert ? '10.0.0' : '9.0.0',
            'sqlite' => '3.35.0',
            'mariadb' => '10.5.0',
            default => null,
        };
        if ($minimum === null) {
            return false;
        }

        // MariaDB can prefix its actual server version for older MySQL clients.
        if ($driver === 'mariadb' && str_starts_with($serverVersion, '5.5.5-')) {
            $serverVersion = substr($serverVersion, 6);
        }

        return preg_match('/\\A([0-9]+\\.[0-9]+(?:\\.[0-9]+)?)(?:[^0-9.]|\\z)/D', $serverVersion, $matches) === 1
            && version_compare($matches[1], $minimum, '>=');
    }

    /**
     * @param array<string,list<string>> $messageHints
     * @param array<string,list<string>> $sqlStates
     * @param array<string,list<string>> $errorCodes
     */
    private static function causedByDriverClassifier(
        string $driver,
        Throwable $e,
        array $messageHints,
        array $sqlStates,
        array $errorCodes,
    ): bool {
        $driver = strtolower($driver);
        if ($e instanceof DBException && $e->atomicClaimInserted() !== null) {
            return false;
        }
        $states = $sqlStates[$driver] ?? [];
        $codes = $errorCodes[$driver] ?? [];
        if ($e instanceof DBException && ($e->nativeSqlState() !== null || $e->nativeDriverCode() !== null)) {
            return self::metadataMatchesStateAndCodeSets($e, $states, $codes);
        }

        if ($e instanceof PDOException && is_array($e->errorInfo) && $e->errorInfo !== []) {
            return self::metadataMatchesStateAndCodeSets($e, $states, $codes);
        }

        $message = $e->getMessage();

        return array_any($messageHints[$driver] ?? $messageHints['default'] ?? [], static fn(string $hint): bool => stripos($message, $hint) !== false)
            || ($e instanceof PDOException && self::metadataMatchesStateAndCodeSets($e, $states, $codes));
    }

    /** @param list<string> $knownCodes */
    private static function matchesKnownDeadlockCode(?string $code, array $knownCodes): bool
    {
        return $code !== null && $code !== '' && in_array($code, $knownCodes, true);
    }

    private static function matchesNativeUniqueMetadata(string $driver, mixed $state, mixed $code): bool
    {
        if (!is_string($state)) {
            return false;
        }

        $nativeCode = match (true) {
            is_int($code) => $code,
            is_string($code) && preg_match('/\\A(?:0|[1-9][0-9]{0,8})\\z/D', $code) === 1 => (int) $code,
            default => null,
        };

        return self::isNativeUniqueViolation($driver, $state, $nativeCode);
    }

    /**
     * @param list<string> $states
     * @param list<string> $codes
     */
    private static function metadataMatchesStateAndCodeSets(PDOException|DBException $e, array $states, array $codes): bool
    {
        if ($e instanceof DBException) {
            return self::matchesKnownDeadlockCode($e->nativeSqlState(), $states)
                || self::matchesKnownDeadlockCode(self::nullableString($e->nativeDriverCode()), $codes);
        }

        $info = $e->errorInfo;
        $state = is_array($info) && isset($info[0]) ? self::nullableString($info[0]) : null;
        $vendor = is_array($info) && isset($info[1]) ? self::nullableString($info[1]) : null;

        return self::matchesKnownDeadlockCode($state, $states) || self::matchesKnownDeadlockCode($vendor, $codes) || self::matchesKnownDeadlockCode((string) $e->getCode(), $codes);
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * @param non-empty-list<string> $parts
     * @return array{string,list<string|null>}
     */
    private static function sqliteClaimEligibilityQuery(array $parts, bool $anyUnique): array
    {
        $table = $parts[count($parts) - 1];
        $schema = count($parts) === 2 ? $parts[0] : null;

        // TEMP objects shadow unqualified main objects. Attached schemas are
        // deliberately outside this initial eligibility contract.
        return [
            "SELECT 1 FROM pragma_table_list AS t
            WHERE t.name = ? COLLATE NOCASE AND t.type = 'table'
            AND t.schema = COALESCE(?, (SELECT p.schema FROM pragma_table_list AS p WHERE p.name = ? COLLATE NOCASE ORDER BY CASE p.schema WHEN 'temp' THEN 0 WHEN 'main' THEN 1 ELSE 2 END LIMIT 1)) COLLATE NOCASE
            AND t.schema IN ('main', 'temp')
            AND (SELECT ignore_check_constraints FROM pragma_ignore_check_constraints) = 0
            AND ((SELECT foreign_keys FROM pragma_foreign_keys) = 1
                OR NOT EXISTS (SELECT 1 FROM pragma_foreign_key_list(t.name, t.schema)))
            AND NOT EXISTS (SELECT 1 FROM temp.sqlite_master WHERE type = 'trigger' AND tbl_name = ? COLLATE NOCASE)
            AND (t.schema = 'temp' OR NOT EXISTS (SELECT 1 FROM main.sqlite_master WHERE type = 'trigger' AND tbl_name = ? COLLATE NOCASE))"
                . ($anyUnique ? ' AND (EXISTS (SELECT 1 FROM pragma_index_list(t.name, t.schema) AS i WHERE i."unique" = 1)
                OR EXISTS (SELECT 1 FROM pragma_table_info(t.name, t.schema) AS c WHERE c.pk > 0))' : ''),
            [$table, $schema, $table, $table, $table],
        ];
    }
}
