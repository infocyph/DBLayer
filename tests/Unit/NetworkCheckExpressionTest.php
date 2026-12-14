<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Tests\Unit;

use Infocyph\DBLayer\Schema\NetworkCheckExpression;
use Infocyph\DBLayer\Schema\NetworkCheckInventoryComparison;

it('normalizes only supported native CHECK expression tree formatting', function (): void {
    $columns = ['quantity', 'minimum'];
    $expected = NetworkCheckExpression::normalize('pgsql', '("quantity" > 0) AND ("minimum" IS NOT NULL)', $columns);
    expect($expected)->not->toBeNull()
        ->and(NetworkCheckExpression::normalize('pgsql', '((quantity > 0) AND (minimum IS NOT NULL))', $columns))->toBe($expected)
        ->and(NetworkCheckExpression::normalize('pgsql', 'quantity >= 0 AND minimum IS NOT NULL', $columns))->not->toBe($expected);
    $sqlServer = NetworkCheckExpression::normalize('mssql', '[quantity] > 0', $columns);
    expect($sqlServer)->not->toBeNull()
        ->and(NetworkCheckExpression::normalize('mssql', '([quantity]>(0))', $columns))->toBe($sqlServer);
    $mysql = NetworkCheckExpression::normalize('mysql', 'quantity > 0', $columns);
    expect($mysql)->not->toBeNull()
        ->and(NetworkCheckExpression::normalize('mysql', "((\x60quantity\x60 > 0))", $columns))->toBe($mysql);
});

it('retains CHECK grouping and literal distinctions and refuses unsupported transformations', function (): void {
    $columns = ['quantity', 'minimum', 'label'];
    $plain = NetworkCheckExpression::normalize('pgsql', 'quantity > 0 AND (minimum > 0 OR minimum IS NULL)', $columns);
    expect($plain)->not->toBeNull()
        ->and(NetworkCheckExpression::normalize('pgsql', '(quantity > 0 AND minimum > 0) OR minimum IS NULL', $columns))->not->toBe($plain);
    $literal = NetworkCheckExpression::normalize('mssql', "[label] = N'a b'", $columns);
    expect($literal)->not->toBeNull()
        ->and(NetworkCheckExpression::normalize('mssql', "[label] = N'ab'", $columns))->not->toBe($literal)
        ->and(NetworkCheckExpression::normalize('mssql', "[label] = 'a b'", $columns))->not->toBe($literal);
    foreach (['quantity::integer > 0', 'CAST(quantity AS integer) > 0', 'quantity COLLATE x > 0', 'custom(quantity) > 0', 'unknown > 0', 'quantity > 0; SELECT 1', 'quantity = ANY (ARRAY[1,2])'] as $expression) {
        expect(NetworkCheckExpression::normalize('pgsql', $expression, $columns))->toBeNull();
    }
});

it('fails closed on unsupported native trees, flags and ambiguous generated CHECK names', function (): void {
    $expected = [['name' => null, 'expression' => 'octet_length("payload") <= 16']];
    $actual = ['name' => 'generated_check', 'expression' => 'octet_length(payload) <= 16', 'enabled' => true, 'validated' => true, 'supported' => true];
    expect(NetworkCheckInventoryComparison::compare('pgsql', $expected, [$actual], ['payload'], ['payload']))->toBe(['status' => 'equivalent', 'differences' => []])
        ->and(NetworkCheckInventoryComparison::compare('pgsql', $expected, [$actual, array_replace($actual, ['name' => 'another_check'])], ['payload'], ['payload'])['status'])->toBe('unsupported')
        ->and(NetworkCheckInventoryComparison::compare('pgsql', $expected, [array_replace($actual, ['supported' => false])], ['payload'], ['payload'])['status'])->toBe('unsupported')
        ->and(NetworkCheckInventoryComparison::compare('pgsql', $expected, [array_replace($actual, ['enabled' => null])], ['payload'], ['payload'])['status'])->toBe('unsupported')
        ->and(NetworkCheckInventoryComparison::compare('pgsql', $expected, [array_replace($actual, ['validated' => false])], ['payload'], ['payload'])['status'])->toBe('mismatch');
});

it('rejects hostile or incomplete native CHECK grammar and excessive nesting', function (): void {
    $columns = ['quantity', 'minimum'];
    foreach ([
        '', 'quantity >', 'quantity > 0 /* hidden */', 'quantity > 0 -- hidden',
        'quantity > 0 OR', 'quantity IN ()', 'quantity > 0; SELECT 1',
        'quantity > 0 AND missing > 0', 'quantity > 0 COLLATE x',
        str_repeat('(', 65) . 'quantity > 0' . str_repeat(')', 65),
        str_repeat('NOT ', 65) . 'quantity > 0',
        str_repeat(' ', 65537) . 'quantity > 0',
    ] as $expression) {
        expect(NetworkCheckExpression::normalize('pgsql', $expression, $columns))->toBeNull();
    }
});

it('does not discard unknown or duplicate explicit native CHECK evidence', function (): void {
    $expected = [['name' => 'positive', 'expression' => '"quantity" > 0']];
    $actual = ['name' => 'positive', 'expression' => 'quantity > 0', 'enabled' => true, 'validated' => true, 'supported' => true];
    expect(NetworkCheckInventoryComparison::compare('pgsql', $expected, [$actual, $actual], ['quantity'], ['quantity'])['status'])->toBe('unsupported')
        ->and(NetworkCheckInventoryComparison::compare('pgsql', $expected, [array_replace($actual, ['validated' => null])], ['quantity'], ['quantity'])['status'])->toBe('unsupported')
        ->and(NetworkCheckInventoryComparison::compare('pgsql', $expected, [array_replace($actual, ['enabled' => null])], ['quantity'], ['quantity'])['status'])->toBe('unsupported')
        ->and(NetworkCheckInventoryComparison::compare('pgsql', [], [$actual], ['quantity'], ['quantity'])['status'])->toBe('mismatch');
});

it('rejects duplicate native names even when separate implicit CHECK expressions match', function (): void {
    $expected = [
        ['name' => null, 'expression' => 'quantity > 0'],
        ['name' => null, 'expression' => 'quantity < 10'],
    ];
    $actual = [
        ['name' => 'generated', 'expression' => 'quantity > 0', 'enabled' => true, 'validated' => true, 'supported' => true],
        ['name' => 'generated', 'expression' => 'quantity < 10', 'enabled' => true, 'validated' => true, 'supported' => true],
    ];
    expect(NetworkCheckInventoryComparison::compare('pgsql', $expected, $actual, ['quantity'], ['quantity'])['status'])->toBe('unsupported');
});
