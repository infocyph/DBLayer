<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Generator;
use Infocyph\DBLayer\Exceptions\SchemaException;

/**
 * Extract explicitly declared CHECKs from native SQLite CREATE TABLE text.
 * Does not interpret or execute expressions.
 *
 * @internal
 * @phpstan-type TokenStream Generator<int,array{token:string,offset:int},mixed,void>
 * @psalm-type TokenStream = Generator<int,array{token:string,offset:int},mixed,void>
 */
final class SQLiteTableDefinitionScanner
{
    /**
     * @return list<array{name:?string,expression:string}>
     * @throws SchemaException
     */
    public static function checks(string $sql): array
    {
        $tokens = self::openBody($sql);
        $checks = self::readBody($tokens, $sql);
        self::validateTail($tokens);

        return $checks;
    }

    /** @throws SchemaException */
    public static function decodeName(string $name): string
    {
        if ($name === '') {
            throw SchemaException::invalid('Missing SQLite identifier.');
        }
        $quote = $name[0];
        if ($quote === '[') {
            return substr($name, 1, -1);
        }
        if (in_array($quote, ["'", '"', '`'], true)) {
            return str_replace($quote . $quote, $quote, substr($name, 1, -1));
        }
        if (preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_$\x80-\xff]*$/D', $name) !== 1) {
            throw SchemaException::invalid('Invalid SQLite identifier in stored definition.');
        }

        return $name;
    }

    /**
     * Return table entries as token lists, preserving nested group boundaries.
     *
     * @return list<list<string>>
     * @throws SchemaException
     */
    public static function entries(string $sql): array
    {
        return array_map(static fn(array $entry): array => array_column($entry, 'token'), self::entryTokens($sql));
    }

    /**
     * Return table entries with original byte offsets for exact expression extraction.
     *
     * @return list<list<array{token:string,offset:int}>>
     * @throws SchemaException
     */
    public static function entryTokens(string $sql): array
    {
        $tokens = self::openBody($sql);
        $entries = self::readEntries($tokens);
        self::validateTail($tokens);

        return $entries;
    }

    /**
     * @param Generator<int,array{token:string,offset:int}|null,mixed,void> $tokens
     * @return array{token:string,offset:int}
     * @throws SchemaException
     */
    private static function currentToken(Generator $tokens): array
    {
        $entry = $tokens->current();
        if ($entry === null) {
            throw SchemaException::invalid('Unexpected end of SQLite table definition.');
        }

        return $entry;
    }

    /**
     * @param TokenStream $tokens
     * @throws SchemaException
     */
    private static function expectToken(Generator $tokens, string $expected): void
    {
        if (!$tokens->valid() || strtoupper(self::currentToken($tokens)['token']) !== $expected) {
            throw SchemaException::invalid('Unexpected SQLite table definition; expected ' . $expected);
        }
        $tokens->next();
    }

    /**
     * @return TokenStream
     * @throws SchemaException
     */
    private static function openBody(string $sql): Generator
    {
        $tokens = SQLiteDdlLexer::tokens($sql);
        self::expectToken($tokens, 'CREATE');
        self::expectToken($tokens, 'TABLE');
        self::readName($tokens);
        if ($tokens->valid() && self::currentToken($tokens)['token'] === '.') {
            $tokens->next();
            self::readName($tokens);
        }
        self::expectToken($tokens, '(');

        return $tokens;
    }

    /**
     * @param TokenStream $tokens
     * @return list<array{name:?string,expression:string}>
     * @throws SchemaException
     */
    private static function readBody(Generator $tokens, string $sql): array
    {
        $checks = [];
        $name = null;
        while ($tokens->valid()) {
            $token = strtoupper(self::currentToken($tokens)['token']);
            if ($token === ')') {
                $tokens->next();

                return $checks;
            }
            if ($token === 'CONSTRAINT') {
                $tokens->next();
                $name = self::readName($tokens);

                continue;
            }
            if ($token === 'CHECK') {
                $tokens->next();
                $checks[] = ['name' => $name, 'expression' => self::readGroup($tokens, $sql)];
            } elseif ($token === '(') {
                self::readGroup($tokens, $sql);
            } else {
                $tokens->next();
            }
            $name = null;
        }

        throw SchemaException::invalid('Unclosed SQLite table definition.');
    }

    /**
     * @param TokenStream $tokens
     * @return list<list<array{token:string,offset:int}>>
     * @throws SchemaException
     */
    private static function readEntries(Generator $tokens): array
    {
        $entries = [];
        $entry = [];
        $depth = 0;
        while ($tokens->valid()) {
            $current = self::currentToken($tokens);
            $token = $current['token'];
            $tokens->next();
            if ($depth !== 0 || !in_array($token, [',', ')'], true)) {
                $depth += match ($token) {
                    '(' => 1,
                    ')' => -1,
                    default => 0,
                };
                $entry[] = $current;

                continue;
            }
            if ($entry === []) {
                throw SchemaException::invalid('Empty SQLite table entry.');
            }
            $entries[] = $entry;
            if ($token === ')') {
                return $entries;
            }
            $entry = [];
        }

        throw SchemaException::invalid('Unclosed SQLite table definition.');
    }

    /**
     * @param TokenStream $tokens
     * @throws SchemaException
     */
    private static function readGroup(Generator $tokens, string $sql): string
    {
        if (!$tokens->valid()) {
            throw SchemaException::invalid('Expected SQLite parenthesized expression.');
        }
        $opening = self::currentToken($tokens);
        if ($opening['token'] !== '(') {
            throw SchemaException::invalid('Expected SQLite parenthesized expression.');
        }
        $start = $opening['offset'] + 1;
        $depth = 1;
        $tokens->next();
        while ($tokens->valid()) {
            $entry = self::currentToken($tokens);
            $tokens->next();
            if ($entry['token'] === '(') {
                $depth++;
            } elseif ($entry['token'] === ')' && --$depth === 0) {
                return trim(substr($sql, $start, $entry['offset'] - $start));
            }
        }

        throw SchemaException::invalid('Unclosed SQLite parenthesized expression.');
    }

    /**
     * @param TokenStream $tokens
     * @throws SchemaException
     */
    private static function readName(Generator $tokens): string
    {
        if (!$tokens->valid()) {
            throw SchemaException::invalid('Missing SQLite identifier.');
        }
        $name = self::currentToken($tokens)['token'];
        $tokens->next();

        return self::decodeName($name);
    }

    /**
     * @param TokenStream $tokens
     * @throws SchemaException
     */
    private static function validateTail(Generator $tokens): void
    {
        $tail = [];
        while ($tokens->valid()) {
            $tail[] = strtoupper(self::currentToken($tokens)['token']);
            $tokens->next();
        }
        if (end($tail) === ';') {
            array_pop($tail);
        }
        if (!in_array($tail, [[], ['STRICT'], ['WITHOUT', 'ROWID'],
            ['STRICT', ',', 'WITHOUT', 'ROWID'], ['WITHOUT', 'ROWID', ',', 'STRICT']], true)) {
            throw SchemaException::invalid('Unsupported SQLite table definition suffix.');
        }
    }
}
