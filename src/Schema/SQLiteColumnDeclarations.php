<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

/** @internal */
final class SQLiteColumnDeclarations
{
    public static function key(string $column): string
    {
        return 'c:' . strtolower($column);
    }

    /**
     * Read explicit column declarations, not expression or index collations.
     *
     * @return array{columns:array<string,array{collation:?string,generatedExpression:?string}>,autoincrement:bool}
     * @throws \Infocyph\DBLayer\Exceptions\SchemaException
     */
    public static function read(string $sql): array
    {
        $declarations = [];
        $autoincrement = false;
        foreach (SQLiteTableDefinitionScanner::entryTokens($sql) as $entry) {
            $tokens = array_column($entry, 'token');
            $autoincrement = $autoincrement || in_array('AUTOINCREMENT', array_map(strtoupper(...), $tokens), true);
            $first = $tokens[0] ?? '';
            if (in_array(strtoupper($first), ['CONSTRAINT', 'PRIMARY', 'UNIQUE', 'CHECK', 'FOREIGN'], true)) {
                continue;
            }
            $declarations[self::key(SQLiteTableDefinitionScanner::decodeName($first))] = [
                'collation' => self::collation($tokens),
                'generatedExpression' => self::generatedExpression($sql, $entry),
            ];
        }

        return ['columns' => $declarations, 'autoincrement' => $autoincrement];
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

    /**
     * @param list<array{token:string,offset:int}> $entry
     */
    private static function generatedExpression(string $sql, array $entry): ?string
    {
        $depth = 0;
        foreach ($entry as $index => $token) {
            if ($index > 0 && $depth === 0 && strtoupper($token['token']) === 'AS'
                && ($entry[$index + 1]['token'] ?? null) === '(') {
                return self::groupExpression($sql, $entry, $index + 1);
            }
            $depth += match ($token['token']) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
        }

        return null;
    }

    /** @param list<array{token:string,offset:int}> $entry */
    private static function groupExpression(string $sql, array $entry, int $opening): ?string
    {
        $start = ($entry[$opening]['offset'] ?? 0) + 1;
        $depth = 0;
        foreach (array_slice($entry, $opening) as $token) {
            if ($token['token'] === '(') {
                $depth++;
            } elseif ($token['token'] === ')' && --$depth === 0) {
                return trim(substr($sql, $start, $token['offset'] - $start));
            }
        }

        return null;
    }
}
