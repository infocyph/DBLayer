<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Tests\Unit;

use Generator;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\Exceptions\ConnectionException;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\RuntimeContext;
use PHPUnit\Framework\Assert;

/**
 * @return array{Connection,Generator<mixed>}
 *
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \InvalidArgumentException
 * @throws \Infocyph\DBLayer\Exceptions\QueryException|\Infocyph\DBLayer\Exceptions\SecurityException|\Throwable
 */
function dblayerTransitionStream(bool $pooled, bool $unbuffered): array
{
    $connection = new Connection(ConnectionConfig::fromArray([
        'driver' => 'sqlite',
        'database' => ':memory:',
        'statement_cache_enabled' => true,
    ]));
    if ($pooled) {
        $connection->markPoolManaged();
    }
    $sql = 'select 1 as id union all select 2 union all select 3';
    $stream = $unbuffered ? $connection->unbufferedStream($sql) : $connection->stream($sql);
    $stream->rewind();
    $row = $stream->current();
    Assert::assertIsArray($row);
    expect($row['id'])->toBe(1);

    return [$connection, $stream];
}

it('enforces cancellation introduced while a stream is paused', function (bool $pooled, bool $unbuffered): void {
    [$connection, $stream] = dblayerTransitionStream($pooled, $unbuffered);
    expect(fn(): mixed => $connection->withQueryCancellation(
        static fn(): bool => true,
        static function () use ($stream): void {
            $stream->next();
        },
    ))->toThrow(ConnectionException::class, 'cancelled');
    expect($connection->scalar('select 42'))->toBe(42);
})->with([[false, false], [true, false], [false, true], [true, true]]);

it('keeps the strictest nested deadline introduced between rows', function (bool $pooled, bool $unbuffered): void {
    [$connection, $stream] = dblayerTransitionStream($pooled, $unbuffered);
    expect(fn(): mixed => $connection->withQueryDeadline(
        0.0,
        fn(): mixed => $connection->withQueryDeadline(60.0, static function () use ($stream): void {
            $stream->next();
        }),
    ))->toThrow(ConnectionException::class);
    expect($connection->hasActiveQueryBudget())->toBeFalse();
})->with([[false, false], [true, false], [false, true], [true, true]]);

it('checks host cancellation activated inside a nested binding between rows', function (bool $pooled): void {
    [$connection, $stream] = dblayerTransitionStream($pooled, false);
    $runtime = RuntimeContext::standalone();
    $request = RequestContext::create($runtime);
    expect(static function () use ($connection, $stream, $runtime, $request): void {
        $connection->withRunwire($runtime, static function () use ($connection, $stream, $runtime, $request): void {
            $request->cancel(CancellationReason::HOST_CANCELLED);
            $connection->withRunwire($runtime, static function () use ($stream): void {
                $stream->next();
            }, $request);
        }, $request);
    })->toThrow(ConnectionException::class, 'cancelled');
    expect($connection->runwireBinding())->toBeNull()
        ->and($connection->hasActiveQueryBudget())->toBeFalse();
})->with([false, true]);

it('checks cancellation after a native fetch before yielding its row', function (bool $pooled): void {
    [$connection, $stream] = dblayerTransitionStream($pooled, false);
    $checks = 0;
    $checker = static function () use (&$checks): bool { return ++$checks >= 2; };
    expect(fn(): mixed => $connection->withQueryCancellation(
        $checker,
        static function () use ($stream): void {
            $stream->next();
        },
    ))->toThrow(ConnectionException::class, 'cancelled');
    expect($checks)->toBe(2);
})->with([false, true]);

it('restores temporary policy after a successful stream advance', function (): void {
    [$connection, $stream] = dblayerTransitionStream(false, false);
    $connection->withQueryCancellation(static fn(): bool => false, static function () use ($stream): void {
            $stream->next();
        });
    $row = $stream->current();
    Assert::assertIsArray($row);
    expect($row['id'])->toBe(2)
        ->and($connection->hasActiveQueryBudget())->toBeFalse();
    $stream->next();
    $row = $stream->current();
    Assert::assertIsArray($row);
    expect($row['id'])->toBe(3);
});
