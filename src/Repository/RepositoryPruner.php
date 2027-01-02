<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Repository;

use Infocyph\DBLayer\Query\QueryBuilder;
use InvalidArgumentException;

/**
 * Explicit bounded pruning service for TableRepository classes.
 *
 * Candidate selection uses the repository-aware query path. Deletion is
 * executed once per primary-key batch, avoiding per-row delete loops. Bulk
 * lifecycle semantics apply; no per-row model events are fabricated.
 */
final readonly class RepositoryPruner
{
    /**
     * @param class-string<TableRepository> $repositoryClass
     */
    public function __construct(
        private string $repositoryClass,
        private ?string $connection = null,
    ) {}

    /**
     * Count rows matching a pruning scope.
     *
     * @param null|callable(RepositoryQuery):void $scope
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function count(?callable $scope = null): int
    {
        $query = $this->query($scope);

        return $query->count();
    }

    /**
     * Prune matching rows in bounded primary-key batches.
     *
     * By default this follows repository delete semantics, including configured
     * soft deletes. Set $force=true for permanent deletion.
     *
     * @param null|callable(RepositoryQuery):void $scope
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Throwable
     */
    public function prune(
        ?callable $scope = null,
        int $chunkSize = 1000,
        bool $force = false,
    ): int {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('Prune chunk size must be at least one.');
        }

        $class = $this->repositoryClass;
        $definition = $class::definition();
        $primaryKey = RepositorySupport::singleKey($definition->keyColumns);

        $deleted = 0;
        $query = $this->query($scope);
        $builder = $query->raw()->select($primaryKey);

        $builder->chunkById(
            $chunkSize,
            function (array $rows) use ($query, $primaryKey, $force, &$deleted): bool {
                $ids = [];

                foreach ($rows as $row) {
                    if (!array_key_exists($primaryKey, $row)) {
                        continue;
                    }
                    $ids[] = $row[$primaryKey];
                }

                if ($ids === []) {
                    return true;
                }

                $batch = clone $query;
                $batch->apply(static function (QueryBuilder $builder) use ($primaryKey, $ids): void {
                    $builder->whereIn($primaryKey, $ids);
                });
                $deleted += $force ? $batch->forceDelete() : $batch->delete();

                return true;
            },
            $primaryKey,
        );

        return $deleted;
    }

    /**
     * @param null|callable(RepositoryQuery):void $scope
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \InvalidArgumentException
     */
    private function query(?callable $scope): RepositoryQuery
    {
        $class = $this->repositoryClass;
        $query = $class::query($this->connection);

        if ($scope !== null) {
            $scope($query);
        }

        return $query;
    }
}
