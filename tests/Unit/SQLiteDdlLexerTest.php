<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Tests\Unit;

use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\SQLiteDdlLexer;

it('lexes SQLite DDL without treating quoted content or comments as SQL tokens', function (): void {
    $sql = <<<'SQL'
        CHECK /* CHECK (bad) */ (coalesce("a""b", 'it''s )') > 0 -- )
          AND [CHECK] <> `a``b` AND café$check <> 1)
        SQL;
    $tokens = iterator_to_array(SQLiteDdlLexer::tokens($sql), false);
    expect(array_column($tokens, 'token'))->toBe([
        'CHECK', '(', 'coalesce', '(', '"a""b"', ',', "'it''s )'", ')',
        '>', '0', 'AND', '[CHECK]', '<', '>', '`a``b`', 'AND', 'café$check', '<', '>', '1', ')',
    ]);
    foreach ($tokens as $entry) {
        expect(substr($sql, $entry['offset'], strlen($entry['token'])))->toBe($entry['token']);
    }
});

it('rejects incomplete SQLite lexical boundaries instead of guessing', function (string $sql): void {
    expect(fn(): array => iterator_to_array(SQLiteDdlLexer::tokens($sql), false))->toThrow(SchemaException::class);
})->with([
    "CHECK ('unclosed",
    'CHECK ("unclosed',
    'CHECK ([unclosed',
    'CHECK (`unclosed',
    'CHECK (1 /* unclosed',
    "CHECK (\0)",
]);
