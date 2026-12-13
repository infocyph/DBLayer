<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Generator;
use Infocyph\DBLayer\Exceptions\SchemaException;

/**
 * SQLite-only lexical boundaries for stored DDL, not an SQL expression parser.
 *
 * @internal
 */
final class SQLiteDdlLexer
{
    private const string TOKEN = <<<'REGEX'
        ~\G(?:
            (?<ignored>[\x09-\x0d\x20]++|--[^\n]*|/\*(?:[^*]++|\*(?!/))*+\*/)
            | '(?:[^']++|'')*+'
            | "(?:[^"]++|"")*+"
            | `(?:[^`]++|``)*+`
            | \[[^\]]*+\]
            | [A-Za-z_\x80-\xff][A-Za-z0-9_$\x80-\xff]*+
            | (?!/\*)[^'"\x60\[\x00]
        )~x
        REGEX;

    /**
     * @return Generator<int,array{token:string,offset:int},void,void>
     * @throws SchemaException
     */
    public static function tokens(string $sql): Generator
    {
        $length = strlen($sql);
        if (str_contains($sql, "\0")) {
            throw SchemaException::invalid('NUL in SQLite table definition.');
        }
        for ($offset = 0; $offset < $length;) {
            if (preg_match(self::TOKEN, $sql, $match, PREG_UNMATCHED_AS_NULL, $offset) !== 1) {
                throw SchemaException::invalid('Unrecognized SQLite DDL token at byte ' . $offset);
            }
            $token = $match[0];
            if ($match['ignored'] === null) {
                yield ['token' => $token, 'offset' => $offset];
            }
            $offset += strlen($token);
        }
    }
}
