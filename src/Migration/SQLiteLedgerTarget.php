<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Migration;

use Infocyph\DBLayer\Exceptions\MigrationException;
use Infocyph\DBLayer\Schema\Dialect\SQLiteSchemaDialect;
use PDO;

/** @internal */
final class SQLiteLedgerTarget
{
    /** @throws MigrationException */
    public static function assertSafe(PDO $writer, string $table): void
    {
        $parts = explode('.', $table);
        if (count($parts) > 2 || strtolower($parts[0]) === 'temp' && count($parts) === 2) {
            throw new MigrationException('SQLite migration ledger requires a permanent database namespace.');
        }
        $name = $parts[count($parts) - 1];
        $namespace = count($parts) === 2 ? $parts[0] : null;
        $statement = $writer->prepare(SQLiteSchemaDialect::RESOLVED_OBJECT_SQL);
        if ($statement === false) {
            throw new MigrationException('Cannot resolve SQLite migration ledger target.');
        }

        try {
            if (!$statement->execute([$name, $namespace])) {
                throw new MigrationException('Cannot resolve SQLite migration ledger target.');
            }
            $row = $statement->fetch(PDO::FETCH_ASSOC);
        } finally {
            $statement->closeCursor();
        }
        if ($row === false) {
            return;
        }
        if (!is_array($row) || ($row['type'] ?? null) !== 'table'
            || !is_string($row['schema'] ?? null)
            || strcasecmp($row['schema'], $namespace ?? 'main') !== 0) {
            throw new MigrationException('SQLite migration ledger target is shadowed or is not a permanent ordinary table.');
        }
    }
}
