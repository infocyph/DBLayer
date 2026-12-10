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

    /**
     * Return native transaction count only when strict any-key INSERT is safe.
     * PDO_SQLSRV manual-commit mode can begin the native transaction on the
     * catalog read. Check the transaction state outside that catalog statement.
     * Reject unmanaged implicit mode before touching the catalog.
     * @throws \LogicException
     */
    public function anyClaimTransactionCount(PDO $pdo, string $physicalTable): ?int
    {
        $parts = explode('.', QueryPayload::validatedIdentifier($physicalTable));
        if (count($parts) > 2) {
            return null;
        }

        $name = implode('.', array_map(static fn(string $part): string => '[' . $part . ']', $parts));
        $statement = $pdo->prepare("DECLARE @claim_owned bit = ?, @claim_eligible bit = 0;
            IF (@claim_owned = 1 OR (@@OPTIONS & 2) = 0)
                AND ((@claim_owned = 0 AND @@TRANCOUNT = 0) OR (@@OPTIONS & 16384) = 0)
            BEGIN
                IF EXISTS (SELECT 1 FROM sys.tables t
            WHERE t.object_id = OBJECT_ID(?, 'U')
            AND HAS_PERMS_BY_NAME(DB_NAME(), 'DATABASE', 'VIEW DEFINITION') = 1
            AND SESSIONPROPERTY('ANSI_WARNINGS') = 1
            AND t.is_memory_optimized = 0 AND t.temporal_type = 0
            AND EXISTS (SELECT 1 FROM sys.indexes i WHERE i.object_id = t.object_id AND i.is_unique = 1 AND i.is_disabled = 0 AND i.is_hypothetical = 0)
            AND NOT EXISTS (SELECT 1 FROM sys.triggers tr WHERE tr.parent_id = t.object_id)
            AND NOT EXISTS (SELECT 1 FROM sys.indexes x WHERE x.object_id = t.object_id AND x.is_unique = 1 AND x.ignore_dup_key = 1)
            AND NOT EXISTS (SELECT 1 FROM sys.check_constraints ck WHERE ck.parent_object_id = t.object_id AND ck.is_disabled = 1)
            AND NOT EXISTS (SELECT 1 FROM sys.foreign_keys fk WHERE fk.parent_object_id = t.object_id AND fk.is_disabled = 1)
            AND NOT EXISTS (SELECT 1 FROM sys.security_predicates sp WHERE sp.target_object_id = t.object_id)
            AND NOT EXISTS (SELECT 1 FROM sys.sql_expression_dependencies d
                JOIN sys.views v ON v.object_id = d.referencing_id
                JOIN sys.indexes vi ON vi.object_id = v.object_id AND vi.is_unique = 1 AND vi.is_disabled = 0 AND vi.is_hypothetical = 0
                WHERE d.referenced_id = t.object_id))
                    SET @claim_eligible = 1;
            END;
            SELECT CASE WHEN @claim_eligible = 1 AND (
                (@claim_owned = 0 AND (@@OPTIONS & 2) = 0 AND @@TRANCOUNT = 0 AND XACT_STATE() <> -1)
                OR ((@@OPTIONS & 16384) = 0 AND @@TRANCOUNT > 0 AND XACT_STATE() = 1)
            ) THEN @@TRANCOUNT END");
        if ($statement === false) {
            return null;
        }

        try {
            if (!$statement->execute([(int) $pdo->inTransaction(), $name])) {
                return null;
            }

            // A multi-statement SQLSRV batch may expose non-row results first.
            // Only the final scalar SELECT is evidence of native eligibility.
            do {
                if ($statement->columnCount() === 1) {
                    $count = $statement->fetchColumn();

                    return is_int($count) || (is_string($count) && ctype_digit($count)) ? (int) $count : null;
                }
            } while ($statement->nextRowset());

            return null;
        } finally {
            $statement->closeCursor();
        }
    }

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
     * Use the same lossless native key conversion in the locked predicate and INSERT projection.
     * @param array<string,mixed> $target
     * @throws \LogicException
     */
    public function conditionalClaimSql(PDO $pdo, string $physicalTable, #[\SensitiveParameter] array $target, string $sql): ?string
    {
        $casts = $this->conditionalClaimKeyCasts($pdo, $physicalTable, $target);
        if ($casts === null) {
            return null;
        }

        $replacements = [];
        foreach ($casts as $column => $cast) {
            if ($cast === '') {
                continue;
            }
            $source = 'source.[' . QueryPayload::validatedIdentifier($column) . ']';
            $replacements[$source] = sprintf($cast, $source);
        }

        return $replacements === [] ? $sql : strtr($sql, $replacements);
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
     * Verify that an expected duplicate did not invalidate caller ownership.
     */
    public function hasPreservedClaimTransaction(PDO $pdo, int $count): bool
    {
        if ($count === 0) {
            return true;
        }

        $statement = $pdo->query('SELECT XACT_STATE(), @@TRANCOUNT');
        if ($statement === false) {
            return false;
        }

        try {
            $row = $statement->fetch(PDO::FETCH_NUM);

            return is_array($row) && in_array($row[0] ?? null, [1, '1'], true)
                && in_array($row[1] ?? null, [$count, (string) $count], true);
        } finally {
            $statement->closeCursor();
        }
    }

    /**
     * Prove an exact enabled unique key and conversion-safe inputs.
     * @param array<string,mixed> $target
     * @throws \LogicException
     */
    public function isConditionalClaimTableEligible(PDO $pdo, string $physicalTable, #[\SensitiveParameter] array $target): bool
    {
        return $this->conditionalClaimKeyCasts($pdo, $physicalTable, $target) !== null;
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

    /**
     * @param array<array-key,mixed> $rows
     * @param array<string,mixed> $target
     * @return array<string,string>|null
     */
    private static function conditionalClaimCasts(array $rows, #[\SensitiveParameter] array $target): ?array
    {
        /** @var array<int,array<string,array{int,int,?string}>> $indexes */
        $indexes = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_numeric($row[0] ?? null) || !is_string($row[1] ?? null)
                || !is_numeric($row[2] ?? null) || !is_numeric($row[3] ?? null)
            ) {
                return null;
            }
            $indexes[(int) $row[0]][$row[1]] = [(int) $row[2], (int) $row[3], is_string($row[4] ?? null) ? $row[4] : null];
        }

        foreach ($indexes as $columns) {
            if (count($columns) !== count($target) || array_diff_key($target, $columns) !== []) {
                continue;
            }

            return self::indexClaimCasts($columns, $target);
        }

        return null;
    }

    private static function exactClaimCast(int $type, int $length, ?string $collation, #[\SensitiveParameter] mixed $value): ?string
    {
        if (self::isExactClaimInteger($type, $value)) {
            return '';
        }

        if (!is_string($value)) {
            return null;
        }

        if ($type === 36) {
            return preg_match('/\\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\\z/D', $value) === 1
                ? 'CAST(%s AS uniqueidentifier)'
                : null;
        }

        return self::exactTextClaimCast($type, $length, $collation, $value);
    }

    private static function exactTextClaimCast(int $type, int $length, ?string $collation, #[\SensitiveParameter] string $value): ?string
    {
        $name = match ($type) {
            167 => 'varchar',
            175 => 'char',
            231 => 'nvarchar',
            239 => 'nchar',
            default => null,
        };
        if ($name === null || $length <= 0 || $collation === null
            || preg_match('/\\A[A-Za-z0-9_]+\\z/D', $collation) !== 1
            || preg_match('/\\A[\\x20-\\x7e]*\\z/D', $value) !== 1
        ) {
            return null;
        }

        $limit = $type === 231 || $type === 239 ? intdiv($length, 2) : $length;
        if ($limit <= 0 || strlen($value) > $limit) {
            return null;
        }

        return 'CAST(%s AS ' . $name . '(' . $limit . ')) COLLATE ' . $collation;
    }

    /**
     * @param array<string,array{int,int,?string}> $columns
     * @param array<string,mixed> $target
     * @return array<string,string>|null
     */
    private static function indexClaimCasts(array $columns, #[\SensitiveParameter] array $target): ?array
    {
        $casts = [];
        foreach (array_keys($target) as $column) {
            [$type, $length, $collation] = $columns[$column];
            $cast = self::exactClaimCast($type, $length, $collation, $target[$column]);
            if ($cast === null) {
                return null;
            }
            $casts[$column] = $cast;
        }

        return $casts;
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

    /**
     * @param array<string,mixed> $target
     * @return array<string,string>|null
     * @throws \LogicException
     */
    private function conditionalClaimKeyCasts(PDO $pdo, string $physicalTable, #[\SensitiveParameter] array $target): ?array
    {
        $parts = explode('.', QueryPayload::validatedIdentifier($physicalTable));
        if (count($parts) > 2 || $target === []) {
            return null;
        }

        $name = implode('.', array_map(static fn(string $part): string => '[' . $part . ']', $parts));
        $statement = $pdo->prepare("SELECT i.index_id, c.name,
            CASE WHEN c.is_nullable = 0 AND c.is_computed = 0 AND c.is_identity = 0 AND c.user_type_id = c.system_type_id THEN c.system_type_id ELSE 0 END,
            c.max_length, c.collation_name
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
            return null;
        }

        try {
            return $statement->execute([$name])
                ? self::conditionalClaimCasts($statement->fetchAll(PDO::FETCH_NUM), $target)
                : null;
        } finally {
            $statement->closeCursor();
        }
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
