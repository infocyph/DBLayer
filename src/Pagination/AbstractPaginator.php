<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Pagination;

use ArrayIterator;
use Traversable;

/**
 * Common paginator plumbing.
 *
 * Handles items, per-page, page index, counting and iteration.
 */
abstract class AbstractPaginator implements PaginatorInterface
{
    /**
     * Current page (1-based).
     */
    protected int $currentPage;

    /**
     * Items per page (>=1).
     */
    protected int $perPage;

    /**
     * @param list<mixed> $items
     */
    public function __construct(/**
     * Current page items.
     */
        protected array $items,
        int $perPage,
        int $currentPage = 1,
    ) {
        $this->perPage = max(1, $perPage);
        $this->currentPage = max(1, $currentPage);
    }

    /**
     * Concrete paginators must implement these.
     */
    #[\Override]
    abstract public function hasMorePages(): bool;

    #[\Override]
    abstract public function lastPage(): ?int;

    /**
     * @return array<string, mixed>
     * @throws \OverflowException
     */
    #[\Override]
    public function meta(): array
    {
        return [
            'current_page' => $this->currentPage(),
            'per_page' => $this->perPage(),
            'total' => $this->total(),
            'last_page' => $this->lastPage(),
            'from' => $this->firstItem(),
            'to' => $this->lastItem(),
            'count' => $this->count(),
            'has_more' => $this->hasMorePages(),
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws \OverflowException
     */
    #[\Override]
    public function toArray(): array
    {
        return [
            'data' => $this->items(),
            'meta' => $this->meta(),
        ];
    }

    #[\Override]
    abstract public function total(): ?int;

    #[\Override]
    public function count(): int
    {
        return \count($this->items);
    }

    #[\Override]
    public function currentPage(): int
    {
        return $this->currentPage;
    }

    /** @throws \OverflowException */
    #[\Override]
    public function firstItem(): ?int
    {
        if ($this->items === []) {
            return null;
        }

        if ($this->currentPage - 1 > intdiv(PHP_INT_MAX - 1, $this->perPage)) {
            throw new \OverflowException('First item exceeds the integer range.');
        }

        return (($this->currentPage - 1) * $this->perPage) + 1;
    }

    /**
     * @return Traversable<int, mixed>
     */
    #[\Override]
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->items);
    }

    /**
     * @return list<mixed>
     */
    #[\Override]
    public function items(): array
    {
        return $this->items;
    }

    /** @throws \OverflowException */
    #[\Override]
    public function jsonSerialize(): mixed
    {
        return $this->toArray();
    }

    /** @throws \OverflowException */
    #[\Override]
    public function lastItem(): ?int
    {
        if ($this->items === []) {
            return null;
        }

        $first = $this->firstItem();

        $remaining = $this->count() - 1;
        if ($first !== null && $first > PHP_INT_MAX - $remaining) {
            throw new \OverflowException('Last item exceeds the integer range.');
        }

        return $first === null ? null : $first + $remaining;
    }

    #[\Override]
    public function perPage(): int
    {
        return $this->perPage;
    }
}
