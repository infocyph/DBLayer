<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Tests\Unit;

use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Driver\Support\DriverProfile;
use PDOException;
use ReflectionClass;

it('clears runtime-only facade state and preserves connection configs', function (): void {
    DB::addConnection([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ], 'runtime_reset');

    DB::enableQueryLog();
    DB::enableProfiler();
    DB::enableTelemetry();

    $listenerCalls = 0;
    DB::listen(static function () use (&$listenerCalls): void {
        $listenerCalls++;
    });

    $thresholdCalls = 0;
    DB::whenQueryingForLongerThan(0.0001, static function () use (&$thresholdCalls): void {
        $thresholdCalls++;
    });

    DB::select('select 1', [], 'runtime_reset');
    $baselineListenerCalls = $listenerCalls;
    $baselineThresholdCalls = $thresholdCalls;
    expect(DB::hasConnection('runtime_reset'))->toBeTrue();

    DB::resetRuntimeState(false);

    expect(DB::hasConnection('runtime_reset'))->toBeTrue();
    expect(DB::getQueryLog())->toBe([]);
    expect(DB::profiler()->profiles())->toBe([]);
    expect(DB::telemetry()['summary']['query_count'])->toBe(0);

    DB::select('select 1', [], 'runtime_reset');

    expect($listenerCalls)->toBe($baselineListenerCalls);
    expect($thresholdCalls)->toBe($baselineThresholdCalls);
});

it('recreates disconnected instances when runtime state reset requests disconnection', function (): void {
    DB::addConnection([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ], 'runtime_reset_disconnect');

    $first = DB::connection('runtime_reset_disconnect');
    $firstId = spl_object_id($first);

    DB::resetRuntimeState(true);

    expect(DB::hasConnection('runtime_reset_disconnect'))->toBeTrue();

    $second = DB::connection('runtime_reset_disconnect');
    expect(spl_object_id($second))->not->toBe($firstId);
});

it('classifies retryable transaction conflicts by driver metadata and message hints', function (): void {
    $mysqlDeadlock = new PDOException('Deadlock found when trying to get lock', 1213);
    $mysqlDeadlock->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];

    $sqliteBusy = new PDOException('database is locked');
    $sqliteBusy->errorInfo = ['HY000', 5, 'database is locked'];

    $pgsqlSerialization = new PDOException('serialization failure');
    $pgsqlSerialization->errorInfo = ['40001', null, 'serialization failure'];

    expect(DriverProfile::causedByRetryableTransactionError('mysql', $mysqlDeadlock))->toBeTrue();
    expect(DriverProfile::causedByRetryableTransactionError('sqlite', $sqliteBusy))->toBeTrue();
    expect(DriverProfile::causedByRetryableTransactionError('pgsql', $pgsqlSerialization))->toBeTrue();
});

it('retries connection errors once by default before stopping', function (): void {
    DB::addConnection([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ], 'runtime_retry_connection_errors');

    $connection = DB::connection('runtime_retry_connection_errors');
    $reflection = new ReflectionClass($connection);
    $shouldRetry = $reflection->getMethod('shouldRetryQuery');

    $connectionError = new PDOException('server has gone away', 2006);
    $connectionError->errorInfo = ['HY000', 2006, 'server has gone away'];

    expect((bool) $shouldRetry->invoke($connection, $connectionError, 1, 'select 1', []))->toBeTrue();
    expect((bool) $shouldRetry->invoke($connection, $connectionError, 2, 'select 1', []))->toBeFalse();
    expect((bool) $shouldRetry->invoke($connection, $connectionError, 1, 'insert into t values (1)', [], true))
        ->toBeFalse();

    $connection->beginNativeTransaction();
    expect((bool) $shouldRetry->invoke($connection, $connectionError, 1, 'select 1', []))->toBeFalse();
    $connection->rollBackNativeTransaction();
});

it('enforces retry max-attempt bounds even when custom policy always retries', function (): void {
    DB::addConnection([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ], 'runtime_retry_bounds');

    $connection = DB::connection('runtime_retry_bounds');
    $reflection = new ReflectionClass($connection);
    $retryPolicy = $reflection->getProperty('queryRetryPolicy');
    $shouldRetry = $reflection->getMethod('shouldRetryQuery');

    $retryPolicy->setValue($connection, static fn(): bool => true);

    $invalidSql = new PDOException('syntax error');
    $invalidSql->errorInfo = ['HY000', 1, 'syntax error'];

    expect((bool) $shouldRetry->invoke($connection, $invalidSql, 1, 'insert into t values (1)', []))->toBeTrue();
    expect((bool) $shouldRetry->invoke($connection, $invalidSql, 5, 'insert into t values (1)', []))->toBeFalse();

    $connectionError = new PDOException('transport was closed');
    $connectionError->errorInfo = ['08006', null, 'transport was closed'];
    expect((bool) $shouldRetry->invoke($connection, $connectionError, 1, 'select 1', []))->toBeTrue()
        ->and((bool) $shouldRetry->invoke($connection, $connectionError, 1, 'insert into t values (1)', [], true))->toBeFalse();
});

it('uses wrapped native metadata before transaction message hints', function (): void {
    $native = new PDOException('redacted');
    $native->errorInfo = ['40001', 7, 'redacted'];
    $failure = \Infocyph\DBLayer\Exceptions\ConnectionException::queryFailed('insert into items values (?)', 'redacted', $native);
    $wrapped = \Infocyph\DBLayer\Exceptions\QueryException::executionFailed('insert into items values (?)', 'redacted', failure: $failure);
    expect(DriverProfile::causedByRetryableTransactionError('pgsql', $wrapped))->toBeTrue();

    $native->errorInfo = ['23505', 7, 'deadlock'];
    $failure = \Infocyph\DBLayer\Exceptions\ConnectionException::queryFailed('insert into items values (?)', 'deadlock', $native);
    expect(DriverProfile::causedByRetryableTransactionError('pgsql', $failure))->toBeFalse();
});

it('prefers actual PDO diagnostics to misleading transaction retry messages', function (): void {
    $native = new PDOException('deadlock in duplicate value');
    $native->errorInfo = ['23000', 1062, 'deadlock in duplicate value'];
    $wrapped = \Infocyph\DBLayer\Exceptions\ConnectionException::fromThrowable($native);

    expect(DriverProfile::causedByDeadlock('mysql', $native))->toBeFalse()
        ->and(DriverProfile::causedByRetryableTransactionError('mysql', $native))->toBeFalse()
        ->and($wrapped->isNativeUniqueViolation('mysql'))->toBeTrue()
        ->and($wrapped->nativeSqlState())->toBe('23000')
        ->and($wrapped->nativeDriverCode())->toBe(1062)
        ->and(DriverProfile::causedByRetryableTransactionError('mysql', $wrapped))->toBeFalse();
});

it('preserves structured uniqueness metadata through transaction failure wrapping', function (string $driver, string $state, int $code, bool $unique): void {
    $native = new PDOException('native diagnostic');
    $native->errorInfo = [$state, $code, 'native diagnostic'];
    $query = \Infocyph\DBLayer\Exceptions\QueryException::fromThrowable($native);
    $transaction = \Infocyph\DBLayer\Exceptions\TransactionException::failed($query);

    expect($transaction->nativeSqlState())->toBe($state)
        ->and($transaction->nativeDriverCode())->toBe($code)
        ->and($transaction->isNativeUniqueViolation($driver))->toBe($unique)
        ->and($transaction->getPrevious())->toBe($query);
})->with([
    ['pgsql', '23505', 7, true], ['pgsql', '23503', 7, false],
    ['mysql', '23000', 1062, true], ['mysql', '23000', 1452, false],
    ['mariadb', '23000', 1062, true], ['mariadb', '23000', 1048, false],
    ['sqlite', '23000', 1555, true], ['sqlite', '23000', 2067, true],
    ['sqlite', '23000', 2579, true], ['sqlite', '23000', 19, false],
    ['sqlite', '23000', 787, false], ['sqlite', '23000', 1299, false],
    ['mssql', '23000', 2601, true], ['mssql', '23000', 2627, true], ['mssql', '23000', 547, false],
]);

it('never retries a known atomic claim outcome through query and transaction wrappers', function (bool $inserted): void {
    $connection = \Infocyph\DBLayer\Exceptions\ConnectionException::atomicClaimPostExecutionFailed($inserted);
    $query = \Infocyph\DBLayer\Exceptions\QueryException::executionFailed('insert into items values (?)', 'database is locked', failure: $connection);
    $transaction = \Infocyph\DBLayer\Exceptions\TransactionException::failed($query);

    foreach ([$connection, $query, $transaction] as $failure) {
        expect($failure->atomicClaimInserted())->toBe($inserted)
            ->and($failure->nativeSqlState())->toBeNull()
            ->and($failure->nativeDriverCode())->toBeNull()
            ->and(DriverProfile::causedByRetryableTransactionError('sqlite', $failure))->toBeFalse()
            ->and(DriverProfile::causedByDeadlock('sqlite', $failure))->toBeFalse();
    }
})->with([true, false]);
