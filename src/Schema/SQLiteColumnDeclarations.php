<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

/** @internal */
final class SQLiteColumnDeclarations
{
    /**
     * Read explicit column collation clauses, not expression or index collations.
     *
     * @return array<string,string>
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public static function collations(string $sql): array
    {
        $collations = [];
        foreach (SQLiteTableDefinitionScanner::entries($sql) as $entry) {
            $first = $entry[0] ?? '';
            if (in_array(strtoupper($first), ['CONSTRAINT', 'PRIMARY', 'UNIQUE', 'CHECK', 'FOREIGN'], true)) {
                continue;
            }
            $collation = self::collation($entry);
            if ($collation !== null) {
                $collations[self::key(SQLiteTableDefinitionScanner::decodeName($first))] = $collation;
            }
        }

        return $collations;
    }

    public static function key(string $column): string
    {
        return 'c:' . strtolower($column);
    }

    /**
     * @param list<string> $entry
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    private static function collation(array $entry): ?string
    {
        $depth = 0;
        $collation = null;
        foreach ($entry as $index => $token) {
            if ($index > 0 && $depth === 0 && strtoupper($token) === 'COLLATE') {
                $collation = SQLiteTableDefinitionScanner::decodeName($entry[$index + 1] ?? '');
            }
            $depth += match ($token) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
        }

        return $collation;
    }
}
