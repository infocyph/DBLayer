<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Repository;

use Infocyph\DBLayer\Query\QueryBuilder;
use InvalidArgumentException;

/** Hydrate already-selected one-of-many winners through the related repository. */
final readonly class RepositoryOneOfManyRelation
{
    /**
     * @throws \InvalidArgumentException
     */
    public function __construct(private int $batchSize = 500)
    {
        if ($batchSize < 1) {
            throw new InvalidArgumentException('Relation batch size must be at least one.');
        }
    }

    /**
     * @param list<array<string,mixed>> $parents
     * @param null|callable(QueryBuilder):void $constraint
     * @return list<array<string,mixed>>
     * @throws \InvalidArgumentException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function load(
        array $parents,
        string $as,
        RelationDefinition $definition,
        ?callable $constraint = null,
    ): array {
        if ($parents === []) {
            return $parents;
        }

        $related = $definition->related
            ?? throw new InvalidArgumentException('One-of-many relation requires a related repository.');
        $parentValues = RepositorySupport::uniqueValues(array_column($parents, $definition->parentKey));
        $winners = new RepositoryOneOfManySelector($this->batchSize)->select($definition, $parentValues);

        if ($winners === []) {
            return $this->attachEmpty($parents, $as);
        }

        $primaryKey = $related::definition()->primaryKey;
        [$columns, $internalColumns] = RepositorySupport::projection($definition->columns, $primaryKey);
        $rowsById = $this->winnerRows(
            $related,
            $primaryKey,
            array_values(array_map(
                static fn(array $winner): mixed => $winner['id'],
                $winners,
            )),
            $columns,
            $internalColumns,
            $constraint,
        );

        foreach ($parents as &$parent) {
            $identity = RepositorySupport::key($parent[$definition->parentKey] ?? null);
            $winner = $winners[$identity] ?? null;
            $parent[$as] = $winner === null
                ? null
                : ($rowsById[RepositorySupport::key($winner['id'])] ?? null);
        }
        unset($parent);

        return $parents;
    }

    /**
     * @param list<array<string,mixed>> $parents
     * @return list<array<string,mixed>>
     */
    private function attachEmpty(array $parents, string $as): array
    {
        foreach ($parents as &$parent) {
            $parent[$as] = null;
        }
        unset($parent);

        return $parents;
    }

    /**
     * @param class-string<TableRepository> $related
     * @param list<mixed> $ids
     * @param list<string> $columns
     * @param list<string> $internalColumns
     * @param null|callable(QueryBuilder):void $constraint
     * @return array<string,array<string,mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    private function winnerRows(
        string $related,
        string $primaryKey,
        array $ids,
        array $columns,
        array $internalColumns,
        ?callable $constraint,
    ): array {
        $batchSize = $related::connection()->safeBatchSize(requested: $this->batchSize);
        $rows = [];

        foreach (array_chunk($ids, $batchSize) as $chunk) {
            $query = $related::query()->apply(
                static function (QueryBuilder $builder) use ($primaryKey, $chunk): void {
                    $builder->whereIn($primaryKey, $chunk);
                },
            );
            if ($constraint !== null) {
                $query->apply($constraint);
            }

            foreach ($query->get($columns) as $candidateRow) {
                $row = RepositorySupport::row($candidateRow);
                if ($row === null || !array_key_exists($primaryKey, $row)) {
                    continue;
                }

                $rows[RepositorySupport::key($row[$primaryKey])] = $this->withoutInternalColumns(
                    $row,
                    $internalColumns,
                );
            }
        }

        return $rows;
    }

    /**
     * @param array<string,mixed> $row
     * @param list<string> $columns
     * @return array<string,mixed>
     */
    private function withoutInternalColumns(array $row, array $columns): array
    {
        foreach ($columns as $column) {
            unset($row[$column]);
        }

        return $row;
    }
}
