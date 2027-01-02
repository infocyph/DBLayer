<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Driver\Concerns;

use Infocyph\DBLayer\Driver\Support\TablePrefixMapper;
use Infocyph\DBLayer\Query\Core\CompiledQuery;
use Infocyph\DBLayer\Query\Core\QueryPayload;
use Infocyph\DBLayer\Query\Core\QueryType;
use Infocyph\DBLayer\Query\Core\SqlOrigin;
use LogicException;

/** Preserve structured execution intent while composing native SQL. */
trait CompilesPayload
{
    private bool $lockingRead = false;

    /** @throws LogicException */
    private function compileChildPayload(QueryPayload $payload): string
    {
        if ($payload->type !== QueryType::SELECT) {
            throw new LogicException('A structured child query must be a SELECT.');
        }

        $logical = $this->logicalTables;
        $virtual = $this->virtualTables;

        try {
            $compiled = $this->compile($payload);
            $this->lockingRead = $this->lockingRead || $compiled->lockingRead;

            return $compiled->sql;
        } finally {
            $this->logicalTables = $logical;
            $this->virtualTables = $virtual;
        }
    }

    /**
     * @throws \LogicException
     */
    private function compilePayload(QueryPayload $payload): CompiledQuery
    {
        $previous = $this->lockingRead;
        $this->lockingRead = $payload->isLockingRead();

        try {
            [$sql, $bindings] = match ($payload->type) {
                QueryType::SELECT => [$this->compileSelect($payload), $payload->bindings],
                QueryType::INSERT => $this->compileInsert($payload), QueryType::UPDATE => $this->compileUpdate($payload),
                QueryType::DELETE => [$this->compileDelete($payload), $payload->bindings], QueryType::TRUNCATE => [$this->compileTruncate($payload), []],
            };

            $claimTable = $payload->type === QueryType::INSERT && in_array($payload->insertMode, ['claim', 'claim-any'], true) ? $this->requireTable($payload) : null;

            return new CompiledQuery(
                $sql,
                $bindings,
                $payload->type,
                SqlOrigin::BUILDER,
                $payload->containsRawFragments,
                claimTable: $claimTable,
                claimPhysicalTable: $claimTable !== null ? TablePrefixMapper::physicalTable($claimTable, $this->tablePrefix) : null,
                claimTarget: $claimTable !== null ? array_intersect_key($payload->insertRows[0], array_fill_keys($payload->uniqueBy, true)) : [],
                lockingRead: $this->lockingRead,
                readPosition: $payload->readPosition,
            );
        } finally {
            $this->lockingRead = $previous;
        }
    }
}
