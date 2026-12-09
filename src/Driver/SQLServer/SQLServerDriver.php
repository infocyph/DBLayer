<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Driver\SQLServer;

use Infocyph\DBLayer\Driver\AbstractPdoDriver;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\DBLayer\Exceptions\QueryException;
use Infocyph\DBLayer\Query\Core\QueryPayload;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/** Microsoft SQL Server driver using Microsoft's PDO_SQLSRV extension. */
final class SQLServerDriver extends AbstractPdoDriver
{
    protected const array CAPABILITIES = [
        'supportsReturning' => true,
        'supportsInsertIgnore' => false,
        'supportsUpsert' => true,
        'supportsSavepoints' => true,
        'supportsSchemas' => true,
        'supportsJson' => true,
        'supportsWindowFunctions' => true,
        'supportsTargetedInsertConflict' => true,
    ];

    protected const string COMPILER_CLASS = SQLServerCompiler::class;

    protected const array DRIVER_DEFAULTS = [
        'host' => '127.0.0.1',
        'port' => 1433,
        'encrypt' => true,
        'trust_server_certificate' => false,
        'application_intent' => 'ReadWrite',
    ];

    protected const string DRIVER_NAME = 'mssql';

    protected const array NETWORK_REQUIRED = ['database', 'host', 'username'];

    protected const ?string TLS_REQUIREMENT_MESSAGE = 'Driver [{driver}] requires encrypted transport. Set encrypt=true and trust_server_certificate=false for verified TLS.';

    #[\Override]
    public function applyReadOnlyTransaction(PDO $pdo): void {}

    #[\Override]
    public function applyStatementTimeout(PDO $pdo, int $timeoutMs): void
    {
        if (!\defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')) {
            return;
        }

        $seconds = $timeoutMs <= 0 ? 0 : max(1, (int) ceil($timeoutMs / 1_000));

        try {
            /** @var int $attribute */
            $attribute = constant('PDO::SQLSRV_ATTR_QUERY_TIMEOUT');
            $pdo->setAttribute($attribute, $seconds);
        } catch (Throwable) {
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
    ): never {
        $mode = $analyze ? 'actual' : 'estimated';
        $unsupportedOptions = array_filter([
            $buffers ? 'buffers' : null,
            $verbose ? 'verbose' : null,
        ]);
        $details = sprintf(
            'requested %s plan for %d-byte SQL on server %s%s',
            $mode,
            strlen($sql),
            $serverVersion ?? 'unknown',
            $unsupportedOptions === [] ? '' : ' with unsupported options: ' . implode(', ', $unsupportedOptions),
        );

        throw QueryException::invalidParameter(
            'explain',
            'SQL Server execution plans require Connection::explain() because SHOWPLAN/STATISTICS modes are session scoped; ' . $details . '.',
        );
    }

    /**
     * @param array<int|string,mixed> $bindings
     * @return list<array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    public function executeExplain(PDO $pdo, string $sql, array $bindings, bool $analyze = false, bool $buffers = false, bool $verbose = false): array
    {
        if ($buffers || $verbose) {
            throw QueryException::invalidParameter('explain', 'SQL Server does not map PostgreSQL buffers/verbose EXPLAIN options.');
        }

        $mode = $analyze ? 'STATISTICS XML' : 'SHOWPLAN_XML';
        if (!\defined('PDO::SQLSRV_ATTR_DIRECT_QUERY')) {
            throw ConnectionException::invalidConfiguration('PDO_SQLSRV direct-query support is required for SQL Server execution plans.');
        }

        /** @var int $directQueryAttribute */
        $directQueryAttribute = \constant('PDO::SQLSRV_ATTR_DIRECT_QUERY');
        $wasDirectQuery = (bool) $pdo->getAttribute($directQueryAttribute);
        $pdo->setAttribute($directQueryAttribute, true);

        try {
            $pdo->exec('SET ' . $mode . ' ON');
            $statement = $pdo->query(SQLServerBindingInterpolator::interpolate($pdo, $sql, $bindings));
            if (!$statement instanceof PDOStatement) {
                throw ConnectionException::invalidConfiguration('Unable to execute SQL Server execution-plan statement.');
            }

            return $this->collectExplainRows($statement);
        } finally {
            try {
                $pdo->exec('SET ' . $mode . ' OFF');
            } catch (PDOException) {
            }
            $pdo->setAttribute($directQueryAttribute, $wasDirectQuery);
        }
    }

    /**
     * Prove an exact enabled unique key and conversion-safe integer inputs.
     * @param array<string,mixed> $target
     * @throws \LogicException
     */
    public function isConditionalClaimTableEligible(PDO $pdo, string $physicalTable, array $target): bool
    {
        $parts = explode('.', QueryPayload::validatedIdentifier($physicalTable));
        if (count($parts) > 2 || $target === []) {
            return false;
        }

        $name = implode('.', array_map(static fn(string $part): string => '[' . $part . ']', $parts));
        $statement = $pdo->prepare("SELECT i.index_id, c.name,
            CASE WHEN c.is_nullable = 0 AND c.is_computed = 0 AND c.is_identity = 0 AND c.user_type_id = c.system_type_id THEN c.system_type_id ELSE 0 END
            FROM sys.tables t
            JOIN sys.indexes i ON i.object_id = t.object_id
            JOIN sys.index_columns ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id AND ic.key_ordinal > 0
            JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
            WHERE t.object_id = OBJECT_ID(?, 'U')
            AND HAS_PERMS_BY_NAME(DB_NAME(), 'DATABASE', 'VIEW DEFINITION') = 1
            AND SESSIONPROPERTY('ANSI_WARNINGS') = 1
            AND t.is_memory_optimized = 0 AND t.temporal_type = 0
            AND i.is_unique = 1 AND i.is_disabled = 0 AND i.is_hypothetical = 0 AND i.has_filter = 0 AND i.type IN (1, 2)
            AND NOT EXISTS (SELECT 1 FROM sys.triggers tr WHERE tr.parent_id = t.object_id)
            AND NOT EXISTS (SELECT 1 FROM sys.indexes x WHERE x.object_id = t.object_id AND x.is_unique = 1 AND x.ignore_dup_key = 1)
            AND NOT EXISTS (SELECT 1 FROM sys.check_constraints ck WHERE ck.parent_object_id = t.object_id AND ck.is_disabled = 1)
            AND NOT EXISTS (SELECT 1 FROM sys.foreign_keys fk WHERE fk.parent_object_id = t.object_id AND fk.is_disabled = 1)
            AND NOT EXISTS (SELECT 1 FROM sys.security_predicates sp WHERE sp.target_object_id = t.object_id)");
        if ($statement === false) {
            return false;
        }

        try {
            return $statement->execute([$name]) && self::matchesConditionalClaimIndex($statement->fetchAll(PDO::FETCH_NUM), $target);
        } finally {
            $statement->closeCursor();
        }
    }

    #[\Override]
    public function maxBindParameters(): int
    {
        return 2_100;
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
            ['charset', 'collation', 'unix_socket', 'ssl_ca', 'ssl_cert', 'ssl_key', 'ssl_verify_server_cert', 'sslmode', 'schema', 'schema_startup', 'read_session_read_only'],
        );
        $this->requireOptionalBooleanSetting($config, 'encrypt', $driver);
        $this->requireOptionalBooleanSetting($config, 'trust_server_certificate', $driver);
        $this->requireOptionalStringSetting($config, 'application_intent', $driver);

        $intent = $config['application_intent'] ?? 'ReadWrite';
        if (!is_string($intent) || !in_array(strtolower($intent), ['readonly', 'readwrite'], true)) {
            $this->throwInvalidConfiguration($driver, "Config key 'application_intent' must be ReadOnly or ReadWrite for driver 'mssql'.");
        }
    }

    #[\Override]
    protected function applyDerivedOptions(#[\SensitiveParameter] array $options, #[\SensitiveParameter] array $config): array
    {
        unset($config['timeout']);

        return parent::applyDerivedOptions($options, $config);
    }

    /** @param array<string,mixed> $config */
    #[\Override]
    protected function buildDsn(#[\SensitiveParameter] array $config, bool $readOnly): string
    {
        $host = $this->stringOrDefault($config['host'] ?? null, '127.0.0.1');
        $port = $this->intOrDefault($config['port'] ?? null, 1433);
        $database = $this->stringOrDefault($config['database'] ?? null, '');
        $encrypt = (bool) ($config['encrypt'] ?? true);
        $trust = (bool) ($config['trust_server_certificate'] ?? false);
        $intent = $readOnly ? 'ReadOnly' : $this->normalizeApplicationIntent($config['application_intent'] ?? 'ReadWrite');

        $parts = [
            'Server=' . $host . ',' . $port,
            'Database=' . $database,
            'Encrypt=' . ($encrypt ? 'yes' : 'no'),
            'TrustServerCertificate=' . ($trust ? 'yes' : 'no'),
            'ApplicationIntent=' . $intent,
        ];

        if (isset($config['timeout']) && is_numeric($config['timeout']) && (int) $config['timeout'] > 0) {
            $parts[] = 'LoginTimeout=' . (int) $config['timeout'];
        }

        return 'sqlsrv:' . implode(';', $parts);
    }

    /** @param array<string,mixed> $config */
    #[\Override]
    protected function defaultPdoOptions(#[\SensitiveParameter] array $config): array
    {
        $options = parent::defaultPdoOptions($config);

        if (\defined('PDO::SQLSRV_ATTR_FETCHES_NUMERIC_TYPE')) {
            /** @var int $attribute */
            $attribute = \constant('PDO::SQLSRV_ATTR_FETCHES_NUMERIC_TYPE');
            $options[$attribute] = true;
        }

        return $options;
    }

    #[\Override]
    protected function hasRequiredTlsConfiguration(#[\SensitiveParameter] array $config): bool
    {
        return (bool) ($config['encrypt'] ?? true);
    }

    #[\Override]
    protected function isTlsEnforcedForConfig(#[\SensitiveParameter] array $config): bool
    {
        return $this->isTlsRequired($config);
    }

    private static function isExactClaimInteger(int $type, mixed $value): bool
    {
        if (!is_int($value)) {
            return false;
        }

        return match ($type) {
            48 => $value >= 0 && $value <= 255,
            52 => $value >= -32768 && $value <= 32767,
            56 => $value >= -2147483648 && $value <= 2147483647,
            127 => true,
            default => false,
        };
    }

    /**
     * @param array<array-key,mixed> $rows
     * @param array<string,mixed> $target
     */
    private static function matchesConditionalClaimIndex(array $rows, array $target): bool
    {
        $indexes = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_numeric($row[0] ?? null) || !is_string($row[1] ?? null) || !is_numeric($row[2] ?? null)) {
                return false;
            }
            $indexes[(int) $row[0]][$row[1]] = (int) $row[2];
        }

        return array_any($indexes, static fn(array $types): bool => count($types) === count($target)
            && array_diff_key($target, $types) === []
            && array_all($target, static fn(mixed $value, string $column): bool => self::isExactClaimInteger($types[$column], $value)));
    }

    /** @return list<array<string,mixed>> */
    private function collectExplainRows(PDOStatement $statement): array
    {
        $planRows = [];

        try {
            do {
                if ($statement->columnCount() === 0) {
                    continue;
                }

                while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                    if ($this->containsShowplanXml($row)) {
                        $planRows[] = $row;
                    }
                }
            } while ($statement->nextRowset());
        } finally {
            $statement->closeCursor();
        }

        return $planRows;
    }

    /** @param array<string,mixed> $row */
    private function containsShowplanXml(array $row): bool
    {
        return array_any($row, static fn(mixed $value): bool => is_string($value) && stripos($value, '<ShowPlanXML') !== false);
    }

    private function normalizeApplicationIntent(mixed $intent): string
    {
        return is_string($intent) && strtolower($intent) === 'readonly' ? 'ReadOnly' : 'ReadWrite';
    }
}
