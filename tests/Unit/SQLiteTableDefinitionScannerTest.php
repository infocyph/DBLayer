<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Tests\Unit;

use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\SQLiteForeignKeyDeclarations;
use Infocyph\DBLayer\Schema\SQLiteNamedConstraints;
use Infocyph\DBLayer\Schema\SQLiteTableDefinitionScanner;

it('extracts explicit SQLite CHECK names and complete nested expressions in declaration order', function (): void {
    $sql = <<<'SQL'
        CREATE TABLE "a(b)" (
            id INTEGER PRIMARY KEY,
            quantity INTEGER CHECK (quantity >= 0) CHECK (quantity < 100),
            description TEXT DEFAULT 'CHECK (ignored)',
            "CHECK" TEXT,
            computed INTEGER GENERATED ALWAYS AS (length(description)) VIRTUAL,
            CONSTRAINT "price""valid" CHECK (round(coalesce(quantity, 0), 2) >= 0),
            CONSTRAINT [status valid] CHECK (description IN ('active)', 'it''s ok')),
            CONSTRAINT 'check name' CHECK (CASE WHEN quantity > 0 THEN 1 ELSE 0 END),
            CONSTRAINT `other``name` CHECK (quantity /* ) CHECK ( */ >= 0)
        ) STRICT
        SQL;

    expect(SQLiteTableDefinitionScanner::checks($sql))->toBe([
        ['name' => null, 'expression' => 'quantity >= 0'],
        ['name' => null, 'expression' => 'quantity < 100'],
        ['name' => 'price"valid', 'expression' => 'round(coalesce(quantity, 0), 2) >= 0'],
        ['name' => 'status valid', 'expression' => "description IN ('active)', 'it''s ok')"],
        ['name' => 'check name', 'expression' => 'CASE WHEN quantity > 0 THEN 1 ELSE 0 END'],
        ['name' => 'other`name', 'expression' => 'quantity /* ) CHECK ( */ >= 0'],
    ]);
});

it('preserves duplicate explicit CHECK names and does not invent names for unnamed checks', function (): void {
    expect(SQLiteTableDefinitionScanner::checks('CREATE TABLE t (id INT CONSTRAINT n CHECK (id > 0) CHECK (id < 5), CONSTRAINT n CHECK (id <> 3))'))
        ->toBe([
            ['name' => 'n', 'expression' => 'id > 0'],
            ['name' => null, 'expression' => 'id < 5'],
            ['name' => 'n', 'expression' => 'id <> 3'],
        ])
        ->and(SQLiteTableDefinitionScanner::checks("CREATE TABLE t (id INTEGER PRIMARY KEY, txt TEXT DEFAULT 'CHECK') WITHOUT ROWID"))->toBe([]);
});

it('rejects unrecognized or unbalanced SQLite table definition boundaries', function (string $sql): void {
    expect(fn(): array => SQLiteTableDefinitionScanner::checks($sql))->toThrow(SchemaException::class);
})->with([
    '',
    'CREATE TABLE',
    'CREATE TABLE t (id INT CHECK',
    'CREATE TABLE t (id INT CONSTRAINT',
    'CREATE VIEW t AS SELECT 1',
    'CREATE VIRTUAL TABLE t USING fts5(a)',
    'CREATE TABLE t (id INT CHECK (id > 0)',
    'CREATE TABLE t (id INT CHECK id)',
    'CREATE TABLE t (id INT) unsupported',
]);

it('splits SQLite table entries only at top-level separators', function (): void {
    $sql = <<<'SQL'
        CREATE TABLE t (
            "a,b" TEXT DEFAULT (coalesce('x,y', 'z')),
            id INT CONSTRAINT `fk``name` REFERENCES parent(id),
            CONSTRAINT [other key] FOREIGN KEY (id, "a,b") REFERENCES other(id, value)
        ) STRICT
        SQL;

    expect(SQLiteTableDefinitionScanner::entries($sql))->toBe([
        ['"a,b"', 'TEXT', 'DEFAULT', '(', 'coalesce', '(', "'x,y'", ',', "'z'", ')', ')'],
        ['id', 'INT', 'CONSTRAINT', '`fk``name`', 'REFERENCES', 'parent', '(', 'id', ')'],
        ['CONSTRAINT', '[other key]', 'FOREIGN', 'KEY', '(', 'id', ',', '"a,b"', ')', 'REFERENCES', 'other', '(', 'id', ',', 'value', ')'],
    ])->and(SQLiteTableDefinitionScanner::decodeName('`fk``name`'))->toBe('fk`name')
        ->and(SQLiteTableDefinitionScanner::decodeName('[other key]'))->toBe('other key');
});

it('rejects truncated or empty SQLite table entries', function (string $sql): void {
    expect(fn(): array => SQLiteTableDefinitionScanner::entries($sql))->toThrow(SchemaException::class);
})->with(['CREATE TABLE t (id INT,)', 'CREATE TABLE t (id INT DEFAULT (1)', 'CREATE TABLE t ()']);

it('extracts explicit SQLite foreign key declarations without guessing inherited names', function (): void {
    $sql = <<<'SQL'
        CREATE TABLE t (
            id INTEGER,
            parent_id INTEGER CONSTRAINT "inline fk" REFERENCES parent(id),
            alternate INTEGER CONSTRAINT non_fk CHECK (alternate >= 0) REFERENCES other,
            label TEXT DEFAULT 'REFERENCES false_target',
            CONSTRAINT [composite fk] FOREIGN KEY (id, parent_id) REFERENCES pair (a, b),
            FOREIGN KEY (alternate) REFERENCES fallback
        )
        SQL;

    expect(SQLiteForeignKeyDeclarations::read($sql))->toBe([
        ['name' => 'inline fk', 'columns' => ['parent_id'], 'referencedTable' => 'parent', 'referencedColumns' => ['id']],
        ['name' => null, 'columns' => ['alternate'], 'referencedTable' => 'other', 'referencedColumns' => []],
        ['name' => 'composite fk', 'columns' => ['id', 'parent_id'], 'referencedTable' => 'pair', 'referencedColumns' => ['a', 'b']],
        ['name' => null, 'columns' => ['alternate'], 'referencedTable' => 'fallback', 'referencedColumns' => []],
    ]);
});

it('retains original SQLite entry byte offsets across comments and quoted text', function (): void {
    $sql = "CREATE TABLE t (id INT, value TEXT AS (printf('%s,)', id /* comment */)))";
    $entries = SQLiteTableDefinitionScanner::entryTokens($sql);
    expect(array_column($entries[0], 'token'))->toBe(['id', 'INT'])
        ->and(array_column($entries[1], 'token'))->toBe(['value', 'TEXT', 'AS', '(', 'printf', '(', "'%s,)'", ',', 'id', ')', ')']);
    foreach ($entries as $entry) {
        foreach ($entry as $token) {
            expect(substr($sql, $token['offset'], strlen($token['token'])))->toBe($token['token']);
        }
    }
});

it('inventories all explicit SQLite constraint names and distinguishes their kinds', function (): void {
    $sql = <<<'SQL'
        CREATE TABLE t (
            id INTEGER CONSTRAINT named_pk PRIMARY KEY,
            value TEXT CONSTRAINT same NOT NULL CONSTRAINT named_unique UNIQUE,
            parent_id INTEGER CONSTRAINT "fk name" REFERENCES parent(id),
            description TEXT DEFAULT 'CONSTRAINT fake CHECK',
            CONSTRAINT Same CHECK (length(description) > 0),
            CONSTRAINT [other fk] FOREIGN KEY (parent_id) REFERENCES other(id)
        )
        SQL;

    expect(SQLiteNamedConstraints::read($sql))->toBe([
        ['name' => 'named_pk', 'kind' => 'PRIMARY'],
        ['name' => 'same', 'kind' => 'NOT'],
        ['name' => 'named_unique', 'kind' => 'UNIQUE'],
        ['name' => 'fk name', 'kind' => 'REFERENCES'],
        ['name' => 'Same', 'kind' => 'CHECK'],
        ['name' => 'other fk', 'kind' => 'FOREIGN'],
    ]);
});

it('requires a unique SQLite constraint name of the requested destructive kind', function (): void {
    $sql = <<<'SQL'
        CREATE TABLE t (
            id INTEGER CONSTRAINT named_pk PRIMARY KEY,
            a INTEGER CONSTRAINT dup NOT NULL,
            b INTEGER CONSTRAINT inline_fk REFERENCES parent(id),
            CONSTRAINT DUP CHECK (a > 0),
            CONSTRAINT only_check CHECK (b > 0),
            CONSTRAINT table_fk FOREIGN KEY (a) REFERENCES parent(id)
        )
        SQL;

    SQLiteNamedConstraints::assertDropKind($sql, 'ONLY_CHECK', 'dropCheck');
    SQLiteNamedConstraints::assertDropKind($sql, 'inline_fk', 'dropForeign');
    SQLiteNamedConstraints::assertDropKind($sql, 'table_fk', 'dropForeign');
    foreach ([['only_check', 'dropForeign'], ['inline_fk', 'dropCheck'], ['dup', 'dropCheck'],
        ['named_pk', 'dropCheck'], ['missing', 'dropForeign'], ['only_check', 'dropPrimary']] as [$name, $kind]) {
        expect(fn() => SQLiteNamedConstraints::assertDropKind($sql, $name, $kind))->toThrow(SchemaException::class);
    }
});
