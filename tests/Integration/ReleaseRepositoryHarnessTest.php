<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

it('measures repository mutations and relation projections as part of complete host requests', function (): void {
    $output = sys_get_temp_dir() . '/dblayer-repository-host-' . bin2hex(random_bytes(6)) . '.json';
    $process = new Process([
        PHP_BINARY, '-d', 'auto_prepend_file=' . dirname(__DIR__, 2) . '/vendor/autoload.php',
        dirname(__DIR__, 2) . '/.automation/scripts/ci/release-host-workload.php',
        '--project=' . dirname(__DIR__, 2), '--output=' . $output,
        '--duration=1', '--warmup=0', '--trials=1', '--concurrency=1', '--revision=' . str_repeat('b', 40),
    ], env: dblayerReleasePostgresEnvironment());
    try {
        $process->mustRun();
        $result = dblayerReadReleaseEvidence($output);
        Assert::assertIsArray($result['runs']);
        $run = $result['runs'][0];
        Assert::assertIsArray($run);
        Assert::assertIsInt($run['successful_requests']);
        expect($result['workload'])->toBe('dblayer-release-host-v2')
            ->and($run['successful_requests'])->toBeGreaterThan(0)
            ->and($run['errors'])->toBe(0)
            ->and($run['worker_process_failures'])->toBe(0)
            ->and($run['writes'])->toBeGreaterThanOrEqual($run['successful_requests'])
            ->and($run['resource_samples'])->toBeGreaterThan(0);
    } finally {
        if (is_file($output)) {
            unlink($output);
        }
    }
});

it('rejects a workload launched without the selected checkout autoloader', function (): void {
    $output = sys_get_temp_dir() . '/dblayer-repository-host-' . bin2hex(random_bytes(6)) . '.json';
    $process = new Process([
        PHP_BINARY, '-d', 'auto_prepend_file=none',
        dirname(__DIR__, 2) . '/.automation/scripts/ci/release-host-workload.php',
        '--project=' . dirname(__DIR__, 2), '--output=' . $output,
        '--duration=1', '--warmup=0', '--trials=1', '--concurrency=1', '--revision=' . str_repeat('b', 40),
    ], env: dblayerReleasePostgresEnvironment());
    try {
        $process->run();
        expect($process->getExitCode())->not->toBe(0)
            ->and($process->getErrorOutput())->toContain('selected checkout Composer autoloader')
            ->and(is_file($output))->toBeFalse();
    } finally {
        if (is_file($output)) {
            unlink($output);
        }
    }
});
