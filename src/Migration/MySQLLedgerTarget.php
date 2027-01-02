<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Migration;

use Infocyph\DBLayer\Exceptions\MigrationException;
use Infocyph\DBLayer\Schema\Dialect\MySQLSchemaDialect;
use PDO;
use PDOException;

/** @internal */
final class MySQLLedgerTarget
{
    /** @throws \Throwable */
    public static function assertSafe(PDO $writer, string $table): void
    {
        if (substr_count($table, '.') > 1) {
            throw new MigrationException('MySQL-family migration ledger requires a local database table.');
        }
        $identity = new MySQLSchemaDialect()->wrap($table);

        try {
            // SHOW CREATE resolves session-local shadows, unlike the permanent table catalog.
            $statement = $writer->query('SHOW CREATE TABLE ' . $identity);
        } catch (PDOException $failure) {
            if (($failure->errorInfo[0] ?? null) === '42S02' && in_array($failure->errorInfo[1] ?? null, [1146, '1146'], true)) {
                return;
            }

            throw $failure;
        }
        if ($statement === false) {
            throw new MigrationException('Cannot resolve MySQL-family migration ledger target.');
        }

        try {
            $row = $statement->fetch(PDO::FETCH_NUM);
        } finally {
            $statement->closeCursor();
        }
        if ($row === false || !is_string($row[1] ?? null) || !str_starts_with($row[1], 'CREATE TABLE ')) {
            throw new MigrationException('MySQL-family migration ledger must be a permanent ordinary table without temporary shadowing.');
        }
    }

    /** @throws \Throwable */
    public static function assertTransactional(PDO $writer, string $table): void
    {
        $parts = explode('.', $table, 2);
        $name = array_pop($parts);
        $statement = $writer->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = COALESCE(?, DATABASE()) AND TABLE_NAME = ?');
        if ($statement === false || !$statement->execute([$parts[0] ?? null, $name])) {
            throw new MigrationException('Cannot verify the migration ledger storage engine.');
        }

        try {
            if ($statement->fetchColumn() !== 'InnoDB') {
                throw new MigrationException('Baseline adoption requires an InnoDB migration ledger.');
            }
        } finally {
            $statement->closeCursor();
        }
    }
}
