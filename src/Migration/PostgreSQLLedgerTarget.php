<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Migration;

use Infocyph\DBLayer\Exceptions\MigrationException;
use PDO;

/** @internal */
final class PostgreSQLLedgerTarget
{
    private ?string $oid = null;

    /** @throws MigrationException */
    public function assertCurrent(PDO $writer, string $table): void
    {
        $resolved = $this->resolve($writer, $table);
        if ($this->oid !== null && $resolved !== $this->oid) {
            throw new MigrationException('PostgreSQL migration ledger lost its original relation identity.');
        }
        $this->oid = $resolved;
    }

    /** @throws MigrationException */
    private function resolve(PDO $writer, string $table): ?string
    {
        $parts = explode('.', $table);
        if (count($parts) > 2) {
            throw new MigrationException('PostgreSQL migration ledger requires a local database relation.');
        }
        $statement = $writer->prepare(
            "SELECT CAST(oid AS text) AS relation_oid, relkind, relpersistence FROM pg_catalog.pg_class WHERE oid = pg_catalog.to_regclass(COALESCE(pg_catalog.quote_ident(CAST(? AS text)) || '.', '') || pg_catalog.quote_ident(?))",
        );
        if ($statement === false) {
            throw new MigrationException('Cannot resolve PostgreSQL migration ledger target.');
        }

        try {
            if (!$statement->execute([count($parts) === 2 ? $parts[0] : null, $parts[count($parts) - 1]])) {
                throw new MigrationException('Cannot resolve PostgreSQL migration ledger target.');
            }
            $row = $statement->fetch(PDO::FETCH_ASSOC);
        } finally {
            $statement->closeCursor();
        }
        if ($row === false) {
            return null;
        }
        if (!in_array($row['relkind'] ?? null, ['r', 'p'], true) || ($row['relpersistence'] ?? null) !== 'p'
            || !is_string($row['relation_oid'] ?? null)) {
            throw new MigrationException('PostgreSQL migration ledger must be a permanent logged table.');
        }

        return $row['relation_oid'];
    }
}
