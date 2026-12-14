<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Tests\Unit;

use Infocyph\DBLayer\Schema\SQLiteCheckInventoryComparison;

it('compares exact CHECK expressions as an order-independent multiset without losing multiplicity', function (): void {
    $anonymous = ['name' => null, 'expression' => '"id" > 0'];
    $named = ['name' => 'valid', 'expression' => '"id" < 100'];
    $expected = [$anonymous, $named, $anonymous];
    expect(SQLiteCheckInventoryComparison::compare($expected, [$named, $anonymous, $anonymous], true, ['id'], ['id']))->toBe([
        'status' => 'equivalent', 'differences' => [],
    ]);
    expect(SQLiteCheckInventoryComparison::compare($expected, [$named, $anonymous], true, ['id'], ['id']))->toBe([
        'status' => 'mismatch',
        'differences' => [[
            'attribute' => 'missing', 'name' => null, 'reason' => 'mismatch', 'expected' => '"id" > 0', 'actual' => null,
        ]],
    ]);
    expect(SQLiteCheckInventoryComparison::compare([$named], [$named, $named], true, ['id'], ['id'])['status'])->toBe('unsupported')
        ->and(SQLiteCheckInventoryComparison::compare([$named], [$named, ['name' => 'VALID', 'expression' => '"id" < 100']], true, ['id'], ['id'])['status'])->toBe('unsupported')
        ->and(SQLiteCheckInventoryComparison::compare([$named], [$named], null, ['id'], ['id'])['status'])->toBe('unsupported')
        ->and(SQLiteCheckInventoryComparison::compare([], [], null, ['id'], ['id'])['status'])->toBe('equivalent');
});

it('preserves casts, grouping, operators, literal bytes and whitespace in exact SQLite CHECK evidence', function (): void {
    $expression = '("id" > 0) AND ("label" IN (\'a b\', \'a\'))';
    $expected = [['name' => 'valid', 'expression' => $expression]];
    foreach ([
        '"id" > 0 AND ("label" IN (\'a b\', \'a\'))',
        '(CAST("id" AS INTEGER) > 0) AND ("label" IN (\'a b\', \'a\'))',
        '("id" >= 0) AND ("label" IN (\'a b\', \'a\'))',
        '("id" > 0) AND ("label" IN (\'ab\', \'a\'))',
        '("id" > 0) AND ("label" IN (\'a b\',\'a\'))',
    ] as $altered) {
        $actual = [['name' => 'valid', 'expression' => $altered]];
        expect(SQLiteCheckInventoryComparison::compare($expected, $actual, true, ['id', 'label'], ['id', 'label']))->toBe([
            'status' => 'mismatch',
            'differences' => [[
                'attribute' => 'expression', 'name' => 'valid', 'reason' => 'mismatch', 'expected' => $expression, 'actual' => $altered,
            ]],
        ]);
    }
});
