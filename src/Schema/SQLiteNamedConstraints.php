<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Exceptions\SchemaException;

/** @internal */
final class SQLiteNamedConstraints
{
    /** @throws SchemaException */
    public static function assertDropKind(string $sql, string $name, string $command): void
    {
        $matches = array_values(array_filter(
            self::read($sql),
            static fn(array $constraint): bool => strcasecmp($constraint['name'], $name) === 0,
        ));
        $kinds = match ($command) {
            'dropCheck' => ['CHECK'],
            'dropForeign' => ['FOREIGN', 'REFERENCES'],
            default => throw SchemaException::invalid('Unsupported SQLite constraint drop kind.'),
        };
        if (count($matches) !== 1 || !in_array($matches[0]['kind'], $kinds, true)) {
            throw SchemaException::invalid('SQLite constraint name is missing, ambiguous or belongs to another kind: ' . $name);
        }
    }

    /**
     * Return explicit constraint names with the following native kind token.
     * Unknown kinds still participate in name collision detection.
     *
     * @return list<array{name:string,kind:string}>
     * @throws SchemaException
     */
    public static function read(string $sql): array
    {
        $constraints = [];
        foreach (SQLiteTableDefinitionScanner::entries($sql) as $entry) {
            array_push($constraints, ...self::entryConstraints($entry));
        }

        return $constraints;
    }

    /**
     * @param list<string> $entry
     * @return list<array{name:string,kind:string}>
     * @throws SchemaException
     */
    private static function entryConstraints(array $entry): array
    {
        $constraints = [];
        $depth = 0;
        $count = count($entry);
        for ($index = 0; $index < $count; $index++) {
            $token = $entry[$index] ?? '';
            if ($depth === 0 && strtoupper($token) === 'CONSTRAINT') {
                $name = SQLiteTableDefinitionScanner::decodeName($entry[++$index] ?? '');
                $kind = strtoupper($entry[$index + 1] ?? '');
                $constraints[] = ['name' => $name, 'kind' => $kind];

                continue;
            }
            $depth += match ($token) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
        }

        return $constraints;
    }
}
