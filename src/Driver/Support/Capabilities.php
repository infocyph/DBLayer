<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Driver\Support;

/**
 * Declared capabilities for a driver / dialect.
 *
 * Core can branch on these instead of using method_exists/instanceof hacks.
 */
final readonly class Capabilities
{
    public function __construct(
        public bool $supportsReturning = false,
        public bool $supportsInsertIgnore = false,
        public bool $supportsUpsert = false,
        public bool $supportsSavepoints = true,
        public bool $supportsSchemas = false,
        public bool $supportsJson = false,
        public bool $supportsWindowFunctions = false,
        public bool $supportsTargetedInsertConflict = false,
        public bool $supportsStrictInsertClaim = false,
    ) {}

    public function supportsAtomicClaim(): bool
    {
        return $this->supportsTargetedInsertConflict || $this->supportsStrictInsertClaim;
    }

    public function withInsertIgnore(bool $enabled = true): self
    {
        return $this->withFlags(['supportsInsertIgnore' => $enabled]);
    }

    public function withJson(bool $enabled = true): self
    {
        return $this->withFlags(['supportsJson' => $enabled]);
    }

    public function withReturning(bool $enabled = true): self
    {
        return $this->withFlags(['supportsReturning' => $enabled]);
    }

    public function withSavepoints(bool $enabled = true): self
    {
        return $this->withFlags(['supportsSavepoints' => $enabled]);
    }

    public function withSchemas(bool $enabled = true): self
    {
        return $this->withFlags(['supportsSchemas' => $enabled]);
    }

    public function withUpsert(bool $enabled = true): self
    {
        return $this->withFlags(['supportsUpsert' => $enabled]);
    }

    public function withWindowFunctions(bool $enabled = true): self
    {
        return $this->withFlags(['supportsWindowFunctions' => $enabled]);
    }

    /**
     * @param array{
     *   supportsReturning?:bool, supportsInsertIgnore?:bool, supportsUpsert?:bool,
     *   supportsSavepoints?:bool, supportsSchemas?:bool, supportsJson?:bool, supportsWindowFunctions?:bool
     * } $flags
     */
    private function withFlags(array $flags): self
    {
        return new self(
            supportsReturning: $flags['supportsReturning'] ?? $this->supportsReturning,
            supportsInsertIgnore: $flags['supportsInsertIgnore'] ?? $this->supportsInsertIgnore,
            supportsUpsert: $flags['supportsUpsert'] ?? $this->supportsUpsert,
            supportsSavepoints: $flags['supportsSavepoints'] ?? $this->supportsSavepoints,
            supportsSchemas: $flags['supportsSchemas'] ?? $this->supportsSchemas,
            supportsJson: $flags['supportsJson'] ?? $this->supportsJson,
            supportsWindowFunctions: $flags['supportsWindowFunctions'] ?? $this->supportsWindowFunctions,
            supportsTargetedInsertConflict: $this->supportsTargetedInsertConflict,
            supportsStrictInsertClaim: $this->supportsStrictInsertClaim,
        );
    }
}
