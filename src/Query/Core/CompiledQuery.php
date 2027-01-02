<?php

// src/Query/Core/CompiledQuery.php

declare(strict_types=1);

namespace Infocyph\DBLayer\Query\Core;

/**
 * Result of driver compilation: raw SQL + bound values + type.
 */
final readonly class CompiledQuery
{
    /**
     * @param list<mixed> $bindings
     * @param array<string,mixed> $claimTarget
     */
    public function __construct(
        public string $sql,
        public array $bindings,
        public QueryType $type,
        public SqlOrigin $origin = SqlOrigin::BUILDER,
        public bool $containsRawFragments = false,
        public ?string $claimTable = null,
        public ?string $claimPhysicalTable = null,
        public array $claimTarget = [],
        public bool $lockingRead = false,
        public ?string $readPosition = null,
    ) {}
}
