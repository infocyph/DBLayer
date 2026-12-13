<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Exceptions\SchemaException;

/**
 * Explicit SQLite FK declarations; native pragma rows remain authoritative.
 *
 * @internal
 * @phpstan-type Declaration array{name:?string,columns:list<string>,referencedTable:string,referencedColumns:list<string>}
 * @psalm-type Declaration = array{name:?string,columns:list<string>,referencedTable:string,referencedColumns:list<string>}
 */
final class SQLiteForeignKeyDeclarations
{
    /**
     * @return list<Declaration>
     * @throws SchemaException
     */
    public static function read(string $sql): array
    {
        $declarations = [];
        foreach (SQLiteTableDefinitionScanner::entries($sql) as $entry) {
            foreach (self::referencePositions($entry) as $position) {
                $declarations[] = self::declaration($entry, $position);
            }
        }

        return $declarations;
    }

    /**
     * @param list<string> $tokens
     * @return array{columns:list<string>,next:int}
     * @throws SchemaException
     */
    private static function columnList(array $tokens, int $offset): array
    {
        if (($tokens[$offset] ?? null) !== '(') {
            throw SchemaException::invalid('Expected SQLite foreign key column list.');
        }
        $columns = [];
        for ($index = $offset + 1; isset($tokens[$index]); $index += 2) {
            $columns[] = SQLiteTableDefinitionScanner::decodeName($tokens[$index]);
            $separator = $tokens[$index + 1] ?? null;
            if ($separator === ')') {
                return ['columns' => $columns, 'next' => $index + 2];
            }
            if ($separator !== ',') {
                break;
            }
        }

        throw SchemaException::invalid('Unsupported SQLite foreign key column list.');
    }

    /**
     * @param list<string> $tokens
     * @return Declaration
     * @throws SchemaException
     */
    private static function declaration(array $tokens, int $position): array
    {
        [$name, $columns] = self::localIdentity($tokens, $position);
        $target = SQLiteTableDefinitionScanner::decodeName($tokens[$position + 1] ?? '');
        $referenced = ($tokens[$position + 2] ?? null) === '('
            ? self::columnList($tokens, $position + 2)['columns']
            : [];

        return ['name' => $name, 'columns' => $columns, 'referencedTable' => $target, 'referencedColumns' => $referenced];
    }

    /**
     * @param list<string> $tokens
     * @return array{?string,list<string>}
     * @throws SchemaException
     */
    private static function localIdentity(array $tokens, int $position): array
    {
        $named = strtoupper($tokens[0] ?? '') === 'CONSTRAINT';
        $start = $named ? 2 : 0;
        if (strtoupper($tokens[$start] ?? '') === 'FOREIGN' && strtoupper($tokens[$start + 1] ?? '') === 'KEY') {
            $local = self::columnList($tokens, $start + 2);
            if ($local['next'] !== $position) {
                throw SchemaException::invalid('Unexpected SQLite table foreign key definition.');
            }

            return [$named ? SQLiteTableDefinitionScanner::decodeName($tokens[1] ?? '') : null, $local['columns']];
        }
        $name = $position >= 2 && strtoupper($tokens[$position - 2] ?? '') === 'CONSTRAINT'
            ? SQLiteTableDefinitionScanner::decodeName($tokens[$position - 1] ?? '')
            : null;

        return [$name, [SQLiteTableDefinitionScanner::decodeName($tokens[0] ?? '')]];
    }

    /**
     * @param list<string> $tokens
     * @return list<int>
     */
    private static function referencePositions(array $tokens): array
    {
        $positions = [];
        $depth = 0;
        foreach ($tokens as $index => $token) {
            if ($depth === 0 && strtoupper($token) === 'REFERENCES') {
                $positions[] = $index;
            }
            $depth += match ($token) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
        }

        return $positions;
    }
}
