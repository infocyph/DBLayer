<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\Driver\Contracts\DriverInterface;
use Infocyph\DBLayer\Exceptions\SchemaException;
use PDO;
use Pdo\Mysql;

/**
 * Open a private MariaDB DDL session on the actual selected writer backend.
 *
 * @internal
 */
final class MariaDBSchemaWriter
{
    /** @throws \Throwable */
    public static function open(DriverInterface $driver, ConnectionConfig $config, PDO $writer): PDO
    {
        self::assertIdle($writer);
        $isolated = $driver->createPdo(self::isolatedConfig($config));
        self::assertIdle($isolated);
        if (!in_array($isolated->getAttribute(PDO::ATTR_PERSISTENT), [false, 0, '0'], true)) {
            throw SchemaException::invalid('MariaDB guarded DDL requires a nonpersistent private session.');
        }
        self::assertSameBackend($writer, $isolated);

        return $isolated;
    }

    /** @throws SchemaException */
    private static function assertIdle(PDO $pdo): void
    {
        if ($pdo->inTransaction() || !in_array(self::scalar($pdo, 'SELECT @@SESSION.autocommit'), [1, '1'], true)
            || !in_array(self::scalar($pdo, 'SELECT @@SESSION.in_transaction'), [0, '0'], true)) {
            throw SchemaException::invalid('MariaDB guarded DDL requires an idle autocommit session.');
        }
    }

    /** @throws \Throwable */
    private static function assertSameBackend(PDO $writer, PDO $isolated): void
    {
        $original = self::connectionId($writer);
        $candidate = self::connectionId($isolated);
        if ($original === $candidate) {
            throw SchemaException::invalid('MariaDB guarded DDL requires a distinct native session.');
        }
        $witness = 'dblayer-schema-' . bin2hex(random_bytes(20));
        if (!in_array(self::scalar($isolated, 'SELECT GET_LOCK(?, 0)', [$witness]), [1, '1'], true)) {
            throw SchemaException::invalid('MariaDB guarded DDL could not acquire its backend identity witness.');
        }
        $seen = self::scalar($writer, 'SELECT IS_USED_LOCK(?)', [$witness]);
        if ($seen !== $candidate && $seen !== (int) $candidate) {
            throw SchemaException::invalid('MariaDB guarded DDL could not prove the same writer backend.');
        }
        if (!in_array(self::scalar($isolated, 'SELECT RELEASE_LOCK(?)', [$witness]), [1, '1'], true)) {
            throw SchemaException::invalid('MariaDB guarded DDL could not release its backend identity witness.');
        }
    }

    /** @throws SchemaException */
    private static function connectionId(PDO $pdo): string
    {
        $value = self::scalar($pdo, 'SELECT CONNECTION_ID()');
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw SchemaException::invalid('MariaDB guarded DDL requires a native connection identity.');
        }

        return (string) $value;
    }

    /** @throws \Throwable */
    private static function isolatedConfig(#[\SensitiveParameter] ConnectionConfig $config): ConnectionConfig
    {
        $data = $config->toArray();
        $options = $data['options'] ?? [];
        if (!is_array($options)) {
            throw SchemaException::invalid('MariaDB guarded DDL received invalid PDO options.');
        }
        $numericOptions = array_filter(
            $options,
            static fn(int|string $key): bool => is_int($key) || ctype_digit($key),
            ARRAY_FILTER_USE_KEY,
        );
        $normalized = array_combine(
            array_map(static fn(int|string $key): int => (int) $key, array_keys($numericOptions)),
            array_values($numericOptions),
        );
        if (array_key_exists(Mysql::ATTR_INIT_COMMAND, $normalized)) {
            throw SchemaException::invalid('MariaDB guarded DDL cannot clone caller-defined PDO initialization commands.');
        }
        $data['persistent'] = false;
        $data['read'] = [];
        $data['write'] = [];
        $data['options'] = array_replace($normalized, [
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_AUTOCOMMIT => true,
            PDO::ATTR_EMULATE_PREPARES => false,
            Mysql::ATTR_MULTI_STATEMENTS => false,
            Mysql::ATTR_USE_BUFFERED_QUERY => true,
        ]);

        return ConnectionConfig::fromArray($data);
    }

    /**
     * @param list<string> $bindings
     * @throws SchemaException
     */
    private static function scalar(PDO $pdo, string $sql, array $bindings = []): mixed
    {
        $statement = $pdo->prepare($sql);
        if ($statement === false) {
            throw SchemaException::invalid('MariaDB guarded DDL could not prepare its session identity query.');
        }

        try {
            if (!$statement->execute($bindings)) {
                throw SchemaException::invalid('MariaDB guarded DDL could not execute its session identity query.');
            }

            return $statement->fetchColumn();
        } finally {
            $statement->closeCursor();
        }
    }
}
