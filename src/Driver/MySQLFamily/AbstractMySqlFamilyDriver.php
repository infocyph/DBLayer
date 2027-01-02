<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Driver\MySQLFamily;

use Infocyph\DBLayer\Driver\AbstractPdoDriver;
use Infocyph\DBLayer\Driver\Support\DriverProfile;
use Infocyph\DBLayer\Query\Core\QueryPayload;
use PDO;
use Pdo\Mysql;
use PDOException;

/**
 * Shared PDO transport/configuration for MySQL-protocol engines.
 *
 * MySQL and MariaDB remain separate concrete drivers. This class contains only
 * protocol-level behavior that is intentionally identical between them.
 */
abstract class AbstractMySqlFamilyDriver extends AbstractPdoDriver
{
    protected const array DRIVER_DEFAULTS = [
        'host' => '127.0.0.1',
        'port' => 3306,
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
    ];

    protected const array NETWORK_OPTIONAL_STRINGS = ['charset'];

    protected const array NETWORK_REQUIRED = ['database'];

    protected const array NETWORK_REQUIRED_ANY = ['host', 'unix_socket'];

    protected const ?string TLS_REQUIREMENT_MESSAGE = 'Driver [{driver}] requires TLS in this environment. Configure ssl_ca/ssl_cert/ssl_key or a ' . \Pdo\Mysql::class . ' ATTR_SSL_* option.';

    #[\Override]
    public function applyReadOnlyTransaction(PDO $pdo): void
    {
        try {
            $pdo->exec('set transaction read only');
        } catch (PDOException) {
            // Native enforcement is best effort.
        }
    }

    /**
     * Classify the actual native execution failure, never a catalog or observer error.
     * @param array{sole:bool,keys:list<string>} $target
     * @throws \LogicException
     */
    public function isStrictClaimDuplicate(#[\SensitiveParameter] PDOException $failure, array $target): bool
    {
        if (!DriverProfile::isNativeUniqueFailure($this->getName(), $failure)) {
            return false;
        }

        if ($target['sole']) {
            return true;
        }

        return self::matchesClaimDiagnostic($failure->errorInfo[2] ?? null, $target['keys']);
    }

    /**
     * Whether a strict claim can be attempted with the current catalog proof.
     * @param list<string> $target
     * @throws \LogicException
     */
    public function isStrictClaimTableEligible(PDO $pdo, string $physicalTable, array $target): bool
    {
        return $target !== [] && $this->strictClaimTarget($pdo, $physicalTable, $target) !== null;
    }

    /**
     * Restore and verify connection-owned constraint enforcement controls.
     *
     * @internal
     * @throws PDOException
     */
    public function restoreConstraintEnforcement(PDO $pdo): void
    {
        $maria = static::DRIVER_NAME === 'mariadb';
        $set = 'SET SESSION foreign_key_checks = 1, SESSION unique_checks = 1';
        $select = 'SELECT @@SESSION.foreign_key_checks, @@SESSION.unique_checks';
        if ($maria) {
            $set .= ', SESSION check_constraint_checks = 1';
            $select .= ', @@SESSION.check_constraint_checks';
        }
        if ($pdo->exec($set) === false) {
            throw new PDOException('Unable to initialize MySQL-family constraint enforcement.');
        }
        $statement = $pdo->query($select);
        if ($statement === false) {
            throw new PDOException('Unable to verify MySQL-family constraint enforcement.');
        }

        try {
            $row = $statement->fetch(PDO::FETCH_NUM);
            if (!is_array($row) || count($row) !== ($maria ? 3 : 2)
                || !array_all($row, static fn(mixed $value): bool => in_array($value, [1, '1'], true))) {
                throw new PDOException('MySQL-family constraint enforcement is not active.');
            }
        } finally {
            $statement->closeCursor();
        }
    }

    /**
     * Resolve the sole-key proof or a narrow catalog-verified multi-key attribution.
     * @param list<string> $target
     * @return array{sole:bool,keys:list<string>}|null
     * @throws \LogicException
     */
    public function strictClaimTarget(PDO $pdo, string $physicalTable, array $target): ?array
    {
        $parts = explode('.', QueryPayload::validatedIdentifier($physicalTable));
        if (count($parts) > 2) {
            return null;
        }

        // Unlike INFORMATION_SCHEMA, SHOW CREATE resolves session temporary tables.
        $quoted = implode('.', array_map(static fn(string $part): string => '`' . $part . '`', $parts));
        $statement = $pdo->query('SHOW CREATE TABLE ' . $quoted);
        if ($statement === false) {
            return null;
        }

        try {
            $row = $statement->fetch(PDO::FETCH_NUM);
            if (!is_array($row) || !is_string($row[1] ?? null) || !str_starts_with($row[1], 'CREATE TABLE ')) {
                return null;
            }
        } finally {
            $statement->closeCursor();
        }

        $schema = count($parts) === 2 ? $parts[0] : null;
        $table = $parts[count($parts) - 1];
        $rows = $this->strictClaimIndexRows($pdo, $schema, $table);

        if ($target === []) {
            return $rows === [] ? null : ['sole' => true, 'keys' => []];
        }

        if (self::matchesSoleUniqueTarget($rows, $target)) {
            return ['sole' => true, 'keys' => []];
        }

        return $this->multiClaimTarget($rows, $target, $table);
    }

    /**
     * @param array<string,mixed> $config
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    #[\Override]
    public function validateConfig(#[\SensitiveParameter] array $config): void
    {
        parent::validateConfig($config);

        $driver = $this->getName();
        $this->rejectUnsupportedSettings(
            $config,
            $driver,
            ['schema', 'schema_startup', 'sslmode', 'encrypt', 'trust_server_certificate', 'application_intent'],
        );
        $this->requireOptionalTokenSetting($config, 'charset', $driver);
        $this->requireOptionalTokenSetting($config, 'collation', $driver);
        $this->requireOptionalBooleanSetting($config, 'ssl_verify_server_cert', $driver);

        foreach (['unix_socket', 'ssl_ca', 'ssl_cert', 'ssl_key'] as $key) {
            $this->requireOptionalStringSetting($config, $key, $driver);
        }
    }

    /**
     * @param array<string,mixed> $config
     */
    #[\Override]
    protected function buildDsn(#[\SensitiveParameter] array $config, bool $readOnly): string
    {
        unset($readOnly);

        $database = $this->stringOrDefault($config['database'] ?? null, '');
        $charset = $this->stringOrDefault($config['charset'] ?? null, 'utf8mb4');

        if (!empty($config['unix_socket'])) {
            $socket = $this->stringOrDefault($config['unix_socket'], '');

            return sprintf('mysql:unix_socket=%s;dbname=%s;charset=%s', $socket, $database, $charset);
        }

        $host = $this->stringOrDefault($config['host'] ?? null, '127.0.0.1');
        $port = $this->intOrDefault($config['port'] ?? null, 3306);

        return sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $host,
            $port,
            $database,
            $charset,
        );
    }

    /**
     * @param array<string,mixed> $config
     * @return array<int,mixed>
     */
    #[\Override]
    protected function defaultPdoOptions(#[\SensitiveParameter] array $config): array
    {
        $options = parent::defaultPdoOptions($config);
        if (!class_exists(Mysql::class)) {
            return $options;
        }

        $collation = $config['collation'] ?? null;
        if (is_string($collation) && $collation !== '') {
            $options[Mysql::ATTR_INIT_COMMAND] = sprintf(
                'SET NAMES %s COLLATE %s',
                $this->stringOrDefault($config['charset'] ?? null, 'utf8mb4'),
                $collation,
            );
        }

        foreach ($this->sslPdoOptions($config) as $attribute => $value) {
            $options[$attribute] = $value;
        }

        $multiStatementsAttr = null;
        if (\defined(Mysql::class . '::ATTR_MULTI_STATEMENTS')) {
            $multiStatementsAttr = Mysql::ATTR_MULTI_STATEMENTS;
        } elseif (\defined('PDO::MYSQL_ATTR_MULTI_STATEMENTS')) {
            /** @var int $multiStatementsAttr */
            $multiStatementsAttr = constant('PDO::MYSQL_ATTR_MULTI_STATEMENTS');
        }

        if ($multiStatementsAttr !== null) {
            $options[$multiStatementsAttr] = false;
        }

        return $options;
    }

    /** @param array<string,mixed> $config */
    #[\Override]
    protected function hasRequiredTlsConfiguration(#[\SensitiveParameter] array $config): bool
    {
        return $this->hasTlsConfiguration($config);
    }

    /** @throws PDOException */
    #[\Override]
    protected function initializePdo(PDO $pdo): void
    {
        $this->restoreConstraintEnforcement($pdo);
    }

    /** @param array<string,mixed> $config */
    #[\Override]
    protected function isTlsEnforcedForConfig(#[\SensitiveParameter] array $config): bool
    {
        if (!empty($config['unix_socket'])) {
            return false;
        }

        return $this->isTlsRequired($config);
    }

    /**
     * @param array<array-key,mixed> $rows
     * @return array<string,list<string>>|null
     */
    private static function claimIndexColumns(array $rows): ?array
    {
        $indexes = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row[0] ?? null) || !is_string($row[1] ?? null)
                || ($row[2] ?? null) !== null || ($row[3] ?? null) !== 'en_US'
                || preg_match('/\\A[A-Za-z_][A-Za-z0-9_]{0,63}\\z/D', $row[0]) !== 1
            ) {
                return null;
            }
            $indexes[$row[0]][] = $row[1];
        }

        return $indexes;
    }

    /** @param list<string> $keys */
    private static function matchesClaimDiagnostic(#[\SensitiveParameter] mixed $message, array $keys): bool
    {
        // Accept only the complete, bounded native English key-name format.
        // Reject quoted/non-ASCII payloads, unexpected qualification and truncation.
        return is_string($message) && strlen($message) < 400
            && preg_match("/\\ADuplicate entry '[\\x20-\\x26\\x28-\\x7e]*' for key '([A-Za-z_][A-Za-z0-9_]*(?:\\.[A-Za-z_][A-Za-z0-9_]*)?)'\\z/D", $message, $matches) === 1
            && in_array($matches[1], $keys, true);
    }

    /**
     * @param array<array-key,mixed> $rows
     * @param list<string> $target
     */
    private static function matchesSoleUniqueTarget(array $rows, array $target): bool
    {
        if (count($rows) !== count($target)) {
            return false;
        }

        $index = null;
        $columns = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row[0] ?? null) || !is_string($row[1] ?? null) || ($row[2] ?? null) !== null) {
                return false;
            }
            $index ??= $row[0];
            if ($index !== $row[0]) {
                return false;
            }
            $columns[] = $row[1];
        }

        return count(array_unique($columns)) === count($target) && array_diff($target, $columns) === [];
    }

    /** @param array<string,mixed> $config */
    private function hasTlsConfiguration(#[\SensitiveParameter] array $config): bool
    {
        foreach (['ssl_ca', 'ssl_cert', 'ssl_key'] as $key) {
            $value = $config[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }

        return $this->optionsContainSslFlag($config['options'] ?? null);
    }

    /**
     * @param array<array-key,mixed> $rows
     * @param list<string> $target
     * @return array{sole:bool,keys:list<string>}|null
     * @throws \LogicException
     */
    private function multiClaimTarget(array $rows, array $target, string $table): ?array
    {
        $indexes = self::claimIndexColumns($rows);
        if ($indexes === null || count($indexes) < 2 || preg_match('/\\A[A-Za-z_][A-Za-z0-9_]{0,63}\\z/D', $table) !== 1) {
            return null;
        }

        $keys = [];
        $qualified = $this->getName() === 'mysql';
        foreach ($indexes as $index => $columns) {
            if (count($columns) !== count($target) || count(array_unique($columns)) !== count($target) || array_diff($target, $columns) !== []) {
                continue;
            }
            $keys[] = $index;
            if ($qualified) {
                $keys[] = $table . '.' . $index;
            }
        }

        return $keys === [] ? null : ['sole' => false, 'keys' => $keys];
    }

    private function optionsContainSslFlag(#[\SensitiveParameter] mixed $options): bool
    {
        if (!is_array($options) || !class_exists(Mysql::class)) {
            return false;
        }

        $sslAttributes = [
            Mysql::ATTR_SSL_CA,
            Mysql::ATTR_SSL_CAPATH,
            Mysql::ATTR_SSL_CERT,
            Mysql::ATTR_SSL_CIPHER,
            Mysql::ATTR_SSL_KEY,
        ];

        return array_any(
            $options,
            static fn(mixed $value, int|string $key): bool => (is_int($key) || ctype_digit($key))
                && in_array((int) $key, $sslAttributes, true)
                && $value !== null
                && $value !== '',
        );
    }

    /**
     * @param array<string,mixed> $config
     * @return array<int,mixed>
     */
    private function sslPdoOptions(#[\SensitiveParameter] array $config): array
    {
        $options = [];
        $attributes = [
            'ssl_ca' => Mysql::ATTR_SSL_CA,
            'ssl_cert' => Mysql::ATTR_SSL_CERT,
            'ssl_key' => Mysql::ATTR_SSL_KEY,
        ];

        foreach ($attributes as $key => $attribute) {
            $value = $config[$key] ?? null;
            if (is_string($value) && $value !== '') {
                $options[$attribute] = $value;
            }
        }

        $verify = $config['ssl_verify_server_cert'] ?? null;
        if (is_bool($verify)) {
            $options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = $verify;
        }

        return $options;
    }

    /**
     * @return array<array-key,mixed>
     * @throws \LogicException
     */
    private function strictClaimIndexRows(PDO $pdo, ?string $schema, string $table): array
    {
        // MySQL hides trigger metadata without TRIGGER privilege. Require a
        // directly visible schema/table grant rather than assume an empty list
        // proves no trigger. Role-only/global grants are not inferred.
        $sql = "SELECT s.INDEX_NAME, s.COLUMN_NAME, s.SUB_PART, @@SESSION.lc_messages
            FROM information_schema.TABLES t
            JOIN information_schema.STATISTICS s ON BINARY s.TABLE_SCHEMA = BINARY t.TABLE_SCHEMA AND BINARY s.TABLE_NAME = BINARY t.TABLE_NAME
            WHERE BINARY t.TABLE_SCHEMA = BINARY COALESCE(?, DATABASE()) AND BINARY t.TABLE_NAME = BINARY ?
            AND t.TABLE_TYPE = 'BASE TABLE' AND t.ENGINE = 'InnoDB' AND s.NON_UNIQUE = 0
            AND (FIND_IN_SET('STRICT_TRANS_TABLES', @@SESSION.sql_mode) OR FIND_IN_SET('STRICT_ALL_TABLES', @@SESSION.sql_mode))
            AND @@SESSION.unique_checks = 1 AND @@SESSION.foreign_key_checks = 1
            AND CURRENT_USER() REGEXP '^[A-Za-z0-9_.-]+@[A-Za-z0-9_.:%-]+$'
            AND (
                EXISTS (SELECT 1 FROM information_schema.SCHEMA_PRIVILEGES g
                    WHERE BINARY g.TABLE_SCHEMA = BINARY t.TABLE_SCHEMA AND g.PRIVILEGE_TYPE = 'TRIGGER'
                    AND BINARY g.GRANTEE = BINARY CONCAT(CHAR(39), SUBSTRING_INDEX(CURRENT_USER(), '@', 1), CHAR(39), '@', CHAR(39), SUBSTRING_INDEX(CURRENT_USER(), '@', -1), CHAR(39)))
                OR EXISTS (SELECT 1 FROM information_schema.TABLE_PRIVILEGES g
                    WHERE BINARY g.TABLE_SCHEMA = BINARY t.TABLE_SCHEMA AND BINARY g.TABLE_NAME = BINARY t.TABLE_NAME AND g.PRIVILEGE_TYPE = 'TRIGGER'
                    AND BINARY g.GRANTEE = BINARY CONCAT(CHAR(39), SUBSTRING_INDEX(CURRENT_USER(), '@', 1), CHAR(39), '@', CHAR(39), SUBSTRING_INDEX(CURRENT_USER(), '@', -1), CHAR(39)))
            )
            AND NOT EXISTS (SELECT 1 FROM information_schema.TRIGGERS x WHERE BINARY x.EVENT_OBJECT_SCHEMA = BINARY t.TABLE_SCHEMA AND BINARY x.EVENT_OBJECT_TABLE = BINARY t.TABLE_NAME)";
        if ($this->getName() === 'mariadb') {
            $sql .= ' AND @@SESSION.check_constraint_checks = 1';
        }
        $statement = $pdo->prepare($sql);
        if ($statement === false) {
            return [];
        }

        try {
            return $statement->execute([$schema, $table]) ? $statement->fetchAll(PDO::FETCH_NUM) : [];
        } finally {
            $statement->closeCursor();
        }
    }
}
