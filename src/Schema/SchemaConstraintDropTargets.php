<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

/** @internal */
final class SchemaConstraintDropTargets
{
    /**
     * @param non-empty-list<string> $statements
     * @param list<array{type:string,from?:string,to?:string,name?:string}> $commands
     * @return array<int,array{type:string,name:string}>
     */
    public static function forDriver(string $driver, array $statements, array $commands): array
    {
        return match ($driver) {
            'sqlite' => self::targets($statements, $commands),
            'pgsql', 'mssql' => self::targets($statements, $commands, true),
            'mariadb' => array_filter(self::targets($statements, $commands), static fn(array $target): bool => $target['type'] === 'dropCheck'),
            default => [],
        };
    }

    /**
     * Guard commands using their compiled statement offsets. Alter commands
     * are emitted after column, index and new constraint statements.
     *
     * @param non-empty-list<string> $statements
     * @param list<array{type:string,from?:string,to?:string,name?:string}> $commands
     * @return array<int,array{type:string,name:string}>
     */
    public static function targets(array $statements, array $commands, bool $includePrimary = false): array
    {
        $offset = count($statements) - count($commands);
        $targets = [];
        $kinds = $includePrimary ? ['dropCheck', 'dropForeign', 'dropPrimary'] : ['dropCheck', 'dropForeign'];
        foreach ($commands as $index => $command) {
            if (in_array($command['type'], $kinds, true)) {
                $targets[$offset + $index] = ['type' => $command['type'], 'name' => $command['name'] ?? ''];
            }
        }

        return $targets;
    }
}
