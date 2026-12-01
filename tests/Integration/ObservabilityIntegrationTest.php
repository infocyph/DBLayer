<?php

declare(strict_types=1);

use Infocyph\DBLayer\DB;

it('executes queries successfully when using retry policy wrappers', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);

    $rows = DB::withQueryRetryPolicy(
        static function (\Throwable $error, int $attempt, string $sql, array $bindings): bool {
            unset($error, $attempt, $sql, $bindings);

            return false;
        },
        static fn (): array => DB::select('select 1 as ok'),
    );

    \PHPUnit\Framework\Assert::assertIsArray($rows);
    expect($rows)->toHaveCount(1);
    \PHPUnit\Framework\Assert::assertIsArray($rows[0]);
    expect($rows[0]['ok'])->toBe(1);
})->with('dblayer_drivers');

it('exports telemetry through a custom exporter callback', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);
    $schemaDriver = dblayerConnectionDriver();
    $table = 'telemetry_probe_' . bin2hex(random_bytes(4));

    DB::enableTelemetry();
    DB::statement(
        sprintf(
            'create table %s (%s, name %s)',
            $table,
            dblayerAutoIncrementPrimaryKey($schemaDriver),
            dblayerStringType($schemaDriver),
        ),
    );
    DB::table($table)->insert(['name' => 'probe']);
    DB::table($table)->select('name')->limit(1)->get();

    $captured = null;

    $payload = DB::flushTelemetry(function (array $telemetry) use (&$captured): void {
        $captured = $telemetry;
    });

    expect($payload['summary']['query_count'])->toBeGreaterThan(0);
    expect($captured)->not->toBeNull();
    \PHPUnit\Framework\Assert::assertIsArray($captured);
    \PHPUnit\Framework\Assert::assertIsArray($captured['summary']);
    expect($captured['summary']['query_count'])->toBeGreaterThan(0);
})->with('dblayer_drivers');

it('builds OpenTelemetry payload and slow-query percentile report', function (string $driver): void {
    dblayerAddConnectionForDriver($driver);
    $schemaDriver = dblayerConnectionDriver();
    $table = 'telemetry_probe_' . bin2hex(random_bytes(4));

    DB::enableTelemetry();
    DB::statement(
        sprintf(
            'create table %s (%s, name %s)',
            $table,
            dblayerAutoIncrementPrimaryKey($schemaDriver),
            dblayerStringType($schemaDriver),
        ),
    );
    DB::table($table)->insert(['name' => 'probe']);

    DB::table($table)->select('name')->limit(1)->get();
    DB::table($table)->select('name')->limit(1)->get();
    DB::table($table)->select('name')->limit(1)->get();

    $otel = DB::telemetryOtel('dblayer-tests');
    \PHPUnit\Framework\Assert::assertIsArray($otel['resourceSpans']);
    $resourceSpan = $otel['resourceSpans'][0];
    \PHPUnit\Framework\Assert::assertIsArray($resourceSpan);
    \PHPUnit\Framework\Assert::assertIsArray($resourceSpan['scopeSpans']);
    $scope = $resourceSpan['scopeSpans'][0];
    \PHPUnit\Framework\Assert::assertIsArray($scope);
    $spans = $scope['spans'];
    \PHPUnit\Framework\Assert::assertIsArray($spans);

    expect(count($spans))->toBeGreaterThan(0);
    \PHPUnit\Framework\Assert::assertIsArray($resourceSpan['resource']);
    \PHPUnit\Framework\Assert::assertIsArray($resourceSpan['resource']['attributes']);
    $attribute = $resourceSpan['resource']['attributes'][0];
    \PHPUnit\Framework\Assert::assertIsArray($attribute);
    \PHPUnit\Framework\Assert::assertIsArray($attribute['value']);
    expect($attribute['value']['stringValue'] ?? null)
        ->toBe('dblayer-tests');

    $report = DB::slowQueryReport([50, 90, 99], 0.0);

    expect($report['count'] ?? 0)->toBeGreaterThan(0);
    \PHPUnit\Framework\Assert::assertIsArray($report['percentiles']);
    expect($report['percentiles']['50'] ?? null)->not->toBeNull();
    expect($report['percentiles']['90'] ?? null)->not->toBeNull();

    $flushed = DB::flushTelemetryOtel(null, 'dblayer-tests');
    \PHPUnit\Framework\Assert::assertIsArray($flushed['resourceSpans']);
    $flushedResource = $flushed['resourceSpans'][0];
    \PHPUnit\Framework\Assert::assertIsArray($flushedResource);
    \PHPUnit\Framework\Assert::assertIsArray($flushedResource['scopeSpans']);
    $flushedScope = $flushedResource['scopeSpans'][0];
    \PHPUnit\Framework\Assert::assertIsArray($flushedScope);
    $flushedSpans = $flushedScope['spans'];

    expect($flushedSpans)->toBeArray();
    expect(DB::telemetry()['summary']['query_count'])->toBe(0);
})->with('dblayer_drivers');

it('records and resets explicitly started profiling measurements', function (): void {
    $profiler = new \Infocyph\DBLayer\Support\Profiler();
    $profiler->enable();
    $profiler->start();
    $profiler->finish('select ?', [1]);
    $profiler->finish('select ?', [2]);

    expect($profiler->getStats()['count'])->toBe(1)
        ->and($profiler->profiles()[0]['bindings'])->toBe([1]);
    $profiler->start();
    $profiler->clear();
    $profiler->finish('select ?', [3]);

    expect($profiler->profiles())->toBe([]);
});
