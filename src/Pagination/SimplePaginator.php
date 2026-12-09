<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Pagination;

/**
 * Lightweight pagination without a known total.
 *
 * Suitable for:
 *  - "Show more" style UIs
 *  - Large datasets where COUNT(*) is too expensive
 */
final class SimplePaginator extends AbstractPaginator
{
    /**
     * @param list<mixed> $items
     */
    public function __construct(
        array $items,
        int $perPage,
        int $currentPage = 1,
        private readonly bool $hasMore = false,
    ) {
        parent::__construct($items, $perPage, $currentPage);
    }

    #[\Override]
    public function hasMorePages(): bool
    {
        return $this->hasMore;
    }

    #[\Override]
    public function lastPage(): ?int
    {
        return null;
    }

    #[\Override]
    public function total(): ?int
    {
        return null;
    }
}
