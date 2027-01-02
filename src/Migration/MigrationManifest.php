<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Migration;

use Closure;
use Infocyph\DBLayer\Exceptions\MigrationException;
use Infocyph\DBLayer\Schema\SchemaManager;

/**
 * @internal
 * @phpstan-type Operation array{transactional?:bool,destructive?:bool,verify?:Closure(SchemaManager):bool}
 * @phpstan-type Options array{dependsOn?:list<string>,irreversible?:bool,apply?:Operation,rollback?:Operation}
 * @phpstan-import-type MigrationRow from MigrationRepository
 * @psalm-import-type MigrationRow from MigrationRepository
 * @psalm-type Operation = array{transactional?:bool,destructive?:bool,verify?:Closure(SchemaManager):bool}
 * @psalm-type Options = array{dependsOn?:list<string>,irreversible?:bool,apply?:Operation,rollback?:Operation}
 */
final class MigrationManifest
{
    /** @var array<array-key,string|null> */
    public readonly array $checksums;

    /** @var array<array-key,list<string>> */
    private array $dependents = [];

    /** @var array<array-key,Migration> */
    private array $migrations = [];

    /** @var array<array-key,Options> */
    private array $options = [];

    /**
     * @param iterable<Migration> $migrations
     * @param array<array-key,Options> $options
     * @param array<array-key,string> $checksums
     * @throws MigrationException
     */
    public function __construct(iterable $migrations, array $options, array $checksums)
    {
        $registered = $this->register($migrations);
        foreach ($options as $key => $option) {
            $id = trim((string) $key);
            if (!isset($registered[$id]) || isset($this->options[$id])) {
                throw new MigrationException('Migration options must identify one registered migration.');
            }
            $this->options[$id] = ['dependsOn' => $this->registerDependencies($id, $option, $registered)] + $option;
        }

        foreach ($this->dependents as &$dependents) {
            sort($dependents, SORT_STRING);
        }
        unset($dependents);

        $normalizedChecksums = [];
        foreach ($checksums as $key => $checksum) {
            $id = trim((string) $key);
            if (!isset($registered[$id]) || isset($normalizedChecksums[$id])) {
                throw new MigrationException('A migration checksum must identify one registered migration.');
            }
            $normalizedChecksums[$id] = MigrationRepository::validatedChecksum($checksum);
        }
        ksort($registered, SORT_STRING);
        $visiting = [];
        foreach (array_keys($registered) as $id) {
            $this->visit((string) $id, $registered, $visiting, $this->migrations);
        }
        $this->checksums = array_replace(array_fill_keys(array_keys($this->migrations), null), $normalizedChecksums);
    }

    /**
     * @param array<array-key,int> $applied
     * @throws MigrationException
     */
    public function assertAppliedDependencies(array $applied): void
    {
        foreach (array_keys($applied) as $id) {
            $missing = array_diff_key(array_fill_keys($this->options[$id]['dependsOn'] ?? [], true), $applied);
            if ($missing !== []) {
                throw new MigrationException(sprintf('Applied migration "%s" has unapplied dependency "%s".', $id, array_key_first($missing)));
            }
        }
    }

    /** @return Operation */
    public function operation(string $id, bool $rollback): array
    {
        return $this->options[trim($id)][$rollback ? 'rollback' : 'apply'] ?? [];
    }

    /**
     * @param array<array-key,int> $applied
     * @return array<array-key,Migration>
     * @throws MigrationException
     */
    public function pending(array $applied, ?string $target): array
    {
        $this->assertAppliedDependencies($applied);

        return array_diff_key($this->select($target), $applied);
    }

    /**
     * @param list<MigrationRow> $rows
     * @param list<MigrationRow> $all
     * @return array<array-key, MigrationRow>
     * @throws MigrationException
     */
    public function rollbackPlan(array $rows, array $all): array
    {
        $selected = [];
        foreach (array_reverse($rows) as $row) {
            $id = trim($row['migration']);
            if (!isset($this->migrations[$id])) {
                throw new MigrationException(sprintf('Applied migration "%s" is not present in the explicit migration manifest.', $id));
            }
            if ($row['baseline'] ?? false) {
                throw new MigrationException(sprintf('Migration "%s" is an adopted baseline and cannot be rolled back.', $id));
            }
            MigrationRepository::assertChecksum($id, $row['checksum'] ?? null, $this->checksums[$id]);
            $selected[$id] = $row;
        }

        $applied = array_combine(array_map(trim(...), array_column($all, 'migration')), array_column($all, 'batch'));
        $selectedIds = array_fill_keys(array_keys($selected), true);
        $ordered = [];
        foreach (array_keys($selectedIds) as $id) {
            $this->visitRollback((string) $id, $applied, $selectedIds, $ordered);
        }

        $plan = [];
        foreach ($ordered as $id) {
            $plan[$id] = $selected[$id];
        }

        return $plan;
    }

    /**
     * Evaluate conditions at execution time so prerequisites may change their result.
     *
     * @param array<array-key,Migration> $pending
     * @return iterable<array-key,Migration>
     * @throws MigrationException
     */
    public function runnable(array $pending, ?string $target = null): iterable
    {
        $target = $target === null ? null : trim($target);
        $skipped = [];
        foreach ($pending as $id => $migration) {
            $dependencies = array_fill_keys($this->options[$id]['dependsOn'] ?? [], true);
            if (array_intersect_key($dependencies, $skipped) === [] && (!$migration instanceof ConditionalMigration || $migration->shouldRun())) {
                yield $id => $migration;

                continue;
            }
            if ((string) $id === $target) {
                throw new MigrationException(sprintf('Target migration "%s" cannot run with its current conditions or dependencies.', $target));
            }
            $skipped[$id] = true;
        }
    }

    /**
     * @return array<array-key,Migration>
     * @throws MigrationException
     */
    public function select(?string $target = null): array
    {
        if ($target === null) {
            return $this->migrations;
        }
        $target = trim($target);
        if (!isset($this->migrations[$target])) {
            throw new MigrationException(sprintf('Migration "%s" is not present in the explicit migration manifest.', $target));
        }
        $visiting = $selected = [];
        $this->visit($target, $this->migrations, $visiting, $selected);

        return $selected;
    }

    /**
     * @param iterable<Migration> $migrations
     * @return array<array-key,Migration>
     * @throws MigrationException
     */
    private function register(iterable $migrations): array
    {
        $registered = [];
        foreach ($migrations as $migration) {
            $id = trim($migration->id());
            if ($id === '') {
                throw new MigrationException('Migration identifiers must not be empty.');
            }
            if (isset($registered[$id])) {
                throw MigrationException::duplicate($id);
            }
            $registered[$id] = $migration;
        }

        return $registered;
    }

    /**
     * @param Options $option
     * @param array<array-key,Migration> $registered
     * @return list<string>
     * @throws MigrationException
     */
    private function registerDependencies(string $id, array $option, array $registered): array
    {
        $operationKeys = ['transactional' => null, 'destructive' => null, 'verify' => null];
        if (array_diff_key($option, ['dependsOn' => null, 'irreversible' => null, 'apply' => null, 'rollback' => null]) !== []
            || array_diff_key($option['apply'] ?? [], $operationKeys) !== []
            || array_diff_key($option['rollback'] ?? [], $operationKeys) !== []) {
            throw new MigrationException(sprintf('Migration "%s" has an unknown manifest option.', $id));
        }
        $dependencies = array_map(trim(...), $option['dependsOn'] ?? []);
        if (count(array_unique($dependencies)) !== count($dependencies)) {
            throw new MigrationException(sprintf('Migration "%s" lists a dependency twice.', $id));
        }
        foreach ($dependencies as $dependency) {
            if (!isset($registered[$dependency])) {
                throw new MigrationException(sprintf('Migration "%s" requires unregistered migration "%s".', $id, $dependency));
            }
            $this->dependents[$dependency][] = $id;
        }
        sort($dependencies, SORT_STRING);

        return $dependencies;
    }

    /**
     * @param array<array-key,Migration> $registered
     * @param array<array-key,true> $visiting
     * @param array<array-key,Migration> $ordered
     * @throws MigrationException
     */
    private function visit(string $id, array $registered, array &$visiting, array &$ordered): void
    {
        if (isset($ordered[$id])) {
            return;
        }
        if (isset($visiting[$id])) {
            throw new MigrationException(sprintf('Migration dependency cycle reaches "%s".', $id));
        }

        $visiting[$id] = true;
        foreach ($this->options[$id]['dependsOn'] ?? [] as $dependency) {
            $this->visit($dependency, $registered, $visiting, $ordered);
        }
        unset($visiting[$id]);
        $ordered[$id] = $registered[$id];
    }

    /**
     * @param array<array-key,int> $applied
     * @param array<array-key,true> $selected
     * @param array<array-key,string> $ordered
     * @throws MigrationException
     */
    private function visitRollback(string $id, array $applied, array $selected, array &$ordered): void
    {
        if (isset($ordered[$id])) {
            return;
        }
        if ($this->options[$id]['irreversible'] ?? false) {
            throw new MigrationException(sprintf('Migration "%s" is irreversible.', $id));
        }
        foreach ($this->dependents[$id] ?? [] as $dependent) {
            if (!isset($applied[$dependent])) {
                continue;
            }
            if (!isset($selected[$dependent])) {
                throw new MigrationException(sprintf('Cannot roll back "%s" while its dependent "%s" is applied.', $id, $dependent));
            }
            $this->visitRollback($dependent, $applied, $selected, $ordered);
        }
        $ordered[$id] = $id;
    }
}
