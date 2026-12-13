<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Migration;

use Infocyph\DBLayer\Exceptions\MigrationException;
use PDO;

/** @internal */
final class NetworkLedgerRelation
{
    private ?string $identity = null;

    public function __construct(private readonly string $driver) {}

    /** @throws MigrationException */
    public function assertCurrent(PDO $writer, string $table): void
    {
        $resolved = $this->resolve($writer, $table);
        if ($this->identity !== null && $resolved !== $this->identity) {
            throw new MigrationException('Migration ledger lost its original relation identity.');
        }
        $this->identity = $resolved;
    }

    /** @throws MigrationException */
    private function resolve(PDO $writer, string $table): ?string
    {
        $parts = explode('.', $table);
        if (count($parts) > 2) {
            throw new MigrationException('Migration ledger requires a local database relation.');
        }
        $sql = match ($this->driver) {
            'pgsql' => "SELECT CAST(oid AS text) AS relation_id, CASE WHEN relkind IN ('r', 'p') AND relpersistence = 'p' THEN 1 ELSE 0 END AS safe_target FROM pg_catalog.pg_class WHERE oid = pg_catalog.to_regclass(COALESCE(pg_catalog.quote_ident(CAST(? AS text)) || '.', '') || pg_catalog.quote_ident(?))",
            'mssql' => "SELECT CAST(object_id AS varchar(20)) + ':' + CONVERT(varchar(33), create_date, 126) AS relation_id, CASE WHEN type = 'U' AND is_ms_shipped = 0 THEN 1 ELSE 0 END AS safe_target FROM sys.objects WHERE object_id = OBJECT_ID(COALESCE(QUOTENAME(?) + '.', '') + QUOTENAME(?))",
            default => throw new MigrationException('Cannot resolve native ledger relation for this driver.'),
        };
        $statement = $writer->prepare($sql);
        if ($statement === false) {
            throw new MigrationException('Cannot resolve migration ledger target.');
        }

        try {
            if (!$statement->execute([count($parts) === 2 ? $parts[0] : null, $parts[count($parts) - 1]])) {
                throw new MigrationException('Cannot resolve migration ledger target.');
            }
            $row = $statement->fetch(PDO::FETCH_ASSOC);
        } finally {
            $statement->closeCursor();
        }
        if ($row === false) {
            return null;
        }
        if (!in_array($row['safe_target'] ?? null, [1, '1'], true) || !is_string($row['relation_id'] ?? null)) {
            throw new MigrationException($this->driver === 'pgsql'
                ? 'PostgreSQL migration ledger must be a permanent logged table.'
                : 'SQL Server migration ledger must be a permanent ordinary table.');
        }

        return $row['relation_id'];
    }
}
