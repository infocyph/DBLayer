<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Tests\Unit;

use Infocyph\DBLayer\Repository\RepositoryOneOfManyOrder;
use Infocyph\DBLayer\Repository\RepositorySupport;

it('compares large numeric strings without float precision loss', function (): void {
    $orders = ['amount' => 'desc'];

    expect(RepositoryOneOfManyOrder::compare(
        ['amount' => '12345678901234567890.13'],
        ['amount' => '12345678901234567890.12'],
        $orders,
    ))->toBeLessThan(0);
});

it('compares exponent and fractional numeric strings exactly', function (): void {
    expect(RepositoryOneOfManyOrder::compare(
        ['amount' => '1e-3'],
        ['amount' => '0.002'],
        ['amount' => 'asc'],
    ))->toBeLessThan(0)
        ->and(RepositoryOneOfManyOrder::compare(
            ['amount' => '-10'],
            ['amount' => '-2'],
            ['amount' => 'asc'],
        ))->toBeLessThan(0);
});

it('preserves large integer and decimal extrema in shared relation aggregate comparison', function (): void {
    expect(RepositorySupport::compare(PHP_INT_MAX, PHP_INT_MAX - 1))->toBe(1)
        ->and(RepositorySupport::compare('12345678901234567890.13', '12345678901234567890.12'))->toBe(1)
        ->and(RepositorySupport::compare('-12345678901234567890.13', '-12345678901234567890.12'))->toBe(-1)
        ->and(RepositorySupport::compare('1e-3', '0.001'))->toBe(0);
});
