<?php

declare(strict_types=1);

use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Events\Events;
use Infocyph\DBLayer\Exceptions\SecurityException;
use Infocyph\DBLayer\Security\RateLimiter;

it('bounds the facade query log by default and retains the newest entries', function (): void {
    Events::forgetAll();
    Events::listen('db.query.executing', static function (): void {});
    Events::listen('db.query.executed', static function (): void {});
    Events::listen('db.query.failed', static function (): void {});

    DB::addConnection([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ], 'bounded_query_log');
    DB::enableQueryLog();

    for ($value = 0; $value < 2_005; $value++) {
        DB::select('select ? as value', [$value], 'bounded_query_log');
    }

    $queryLog = DB::getQueryLog();

    expect($queryLog)->toHaveCount(2_000);
    expect($queryLog[0]['bindings'] ?? null)->toBe([5]);
    expect($queryLog[1_999]['bindings'] ?? null)->toBe([2_004]);
});

it('restores the default query log bound when passed null', function (): void {
    DB::setMaxQueryLogEntries(2);
    DB::setMaxQueryLogEntries(null);

    $reflection = new ReflectionClass(DB::class);
    $property = $reflection->getProperty('maxQueryLogEntries');

    expect($property->getValue())->toBe(2_000);
});

it('bounds executor query logs and restores their safe default', function (): void {
    DB::addConnection([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ], 'bounded_executor_log');

    $executor = DB::connection('bounded_executor_log')->getExecutorInstance();
    $executor->setMaxQueryLogEntries(2);
    $executor->setMaxQueryLogEntries(null);
    $executor->enableQueryLog();

    for ($value = 0; $value < 2_005; $value++) {
        $executor->raw('select ? as value', [$value]);
    }

    $queryLog = $executor->getQueryLog();

    expect($queryLog)->toHaveCount(2_000);
    expect($queryLog[0]['bindings'] ?? null)->toBe([5]);
    expect($queryLog[1_999]['bindings'] ?? null)->toBe([2_004]);
});

it('fails closed when active rate limit storage reaches its bound', function (): void {
    $limiter = new RateLimiter(2);
    $limiter->check('tenant-a', 10, 60);
    $limiter->check('tenant-b', 10, 60);

    expect(static fn() => $limiter->check('tenant-c', 10, 60))
        ->toThrow(SecurityException::class, 'storage capacity');
});

it('purges expired rate limit buckets before enforcing capacity', function (): void {
    $limiter = new RateLimiter(1);
    $reflection = new ReflectionClass($limiter);
    $storage = $reflection->getProperty('storage');
    $expiresAt = $reflection->getProperty('expiresAt');

    $storage->setValue($limiter, ['expired:1' => 1]);
    $expiresAt->setValue($limiter, ['expired:1' => (float) hrtime(true) / 1_000_000_000.0 - 1.0]);

    $limiter->check('current', 10, 60);

    expect($limiter->getStats())->toBe([
        'total_keys' => 1,
        'total_requests' => 1,
    ]);
});

it('anchors process-local rate-limit windows and isolates TTL values', function (): void {
    $limiter = new RateLimiter();

    $limiter->check('tenant-a', 10, 1);
    $limiter->check('tenant-a', 10, 1);
    $limiter->check('tenant-a', 10, 60);

    expect($limiter->getCount('tenant-a', 1))->toBe(2)
        ->and($limiter->getCount('tenant-a', 60))->toBe(1)
        ->and($limiter->getStats())->toBe([
            'total_keys' => 2,
            'total_requests' => 3,
        ]);
});

it('rejects non-positive rate limit storage capacity', function (int $capacity): void {
    expect(static fn() => new RateLimiter($capacity))
        ->toThrow(SecurityException::class, 'capacity must be greater than zero');
})->with([0, -1]);

it('resets only the exact process-local rate limit identity across TTL windows', function (): void {
    $limiter = new RateLimiter();
    $limiter->check('tenant', 1, 60);
    $limiter->check('tenant', 1, 120);
    $limiter->check('tenant:child', 1, 60);
    $limiter->check('tenant:child:60', 1, 60);

    $limiter->reset('tenant');
    expect($limiter->getCount('tenant', 60))->toBe(0)
        ->and($limiter->getCount('tenant', 120))->toBe(0)
        ->and($limiter->getCount('tenant:child', 60))->toBe(1)
        ->and($limiter->getCount('tenant:child:60', 60))->toBe(1);
    expect(fn() => $limiter->check('tenant:child', 1, 60))->toThrow(SecurityException::class);
});

it('does not expose rate limit identifiers in rejection messages', function (): void {
    $limiter = new RateLimiter();
    $identifier = 'private-session-identifier';
    $limiter->check($identifier, 1, 60);

    try {
        $limiter->check($identifier, 1, 60);
        throw new LogicException('Expected rate limit rejection.');
    } catch (\Infocyph\DBLayer\Exceptions\SecurityException $failure) {
        expect($failure->getMessage())->toContain('Rate limit exceeded')
            ->and($failure->getMessage())->not->toContain($identifier)
            ->and($limiter->getCount($identifier, 60))->toBe(2);
    }
});
