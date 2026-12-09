<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Pagination;

/**
 * Pagination with a known total count and page count.
 *
 * Suitable for:
 *  - classic OFFSET/LIMIT queries with COUNT(*)
 *  - admin listings, reporting UIs
 */
final class LengthAwarePaginator extends AbstractPaginator
{
    /**
     * Total matching items.
     */
    private readonly int $total;

    /**
     * @param list<mixed> $items
     */
    public function __construct(array $items, int $total, int $perPage, int $currentPage = 1)
    {
        parent::__construct($items, $perPage, $currentPage);

        $this->total = max(0, $total);
    }

    #[\Override]
    public function hasMorePages(): bool
    {
        return $this->currentPage < $this->lastPage();
    }

    #[\Override]
    public function lastPage(): int
    {
        if ($this->total === 0) {
            return 1;
        }

        return intdiv($this->total - 1, $this->perPage) + 1;
    }

    #[\Override]
    public function total(): int
    {
        return $this->total;
    }
}
