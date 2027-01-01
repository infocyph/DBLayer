<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * @param array<string,mixed> $manifest
 * @return array<string,mixed>
 * @throws \Symfony\Component\Yaml\Exception\ParseException
 * @throws \RuntimeException
 * @throws \Symfony\Component\Process\Exception\LogicException
 * @throws \Symfony\Component\Process\Exception\ProcessFailedException
 * @throws \Symfony\Component\Process\Exception\RuntimeException
 * @throws \Symfony\Component\Process\Exception\ProcessTimedOutException
 * @throws \Symfony\Component\Process\Exception\ProcessSignaledException
 */
function dblayerRunWorkflowManifestSetup(string $workflowName, string $job, string $stepName, array $manifest): array
{
    /** @var array{jobs:array<string,array{steps:list<array{name?:string,run?:string}>}>} $workflow */
    $workflow = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/' . $workflowName);
    $step = array_find($workflow['jobs'][$job]['steps'], static fn(array $step): bool => ($step['name'] ?? null) === $stepName);
    if ($step === null || preg_match("/php <<'PHP'\n(.+?)\nPHP(?:\n|$)/s", $step['run'] ?? '', $matches) !== 1) {
        throw new RuntimeException('Workflow manifest setup script was not found.');
    }
    $directory = sys_get_temp_dir() . '/dblayer-workflow-setup-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    try {
        file_put_contents($directory . '/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $process = new Process([PHP_BINARY], $directory);
        $process->setInput($matches[1]);
        $process->mustRun();
        /** @var array<string,mixed> $prepared */
        $prepared = json_decode((string) file_get_contents($directory . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        return $prepared;
    } finally {
        dblayerRemoveTestPath($directory);
    }
}

it('prepares a historical baseline without changing its production dependency contract', function (): void {
    $manifest = [
        'name' => 'infocyph/dblayer',
        'require' => ['php' => '^8.4', 'infocyph/arraykit' => '^5.3', 'infocyph/cachelayer' => '^4.0'],
        'require-dev' => ['infocyph/phpforge' => 'dev-main@dev', 'tomasvotruba/cognitive-complexity' => '1.2.0'],
        'autoload' => ['psr-4' => ['Infocyph\\DBLayer\\' => 'src/']],
        'autoload-dev' => ['classmap' => ['tests/']],
        'config' => ['sort-packages' => true],
    ];
    $prepared = dblayerRunWorkflowManifestSetup('release-performance.yml', 'release-performance', 'Prepare baseline production manifest', $manifest);

    expect($prepared)->not->toHaveKey('require-dev')->not->toHaveKey('autoload-dev')
        ->and($prepared['require'])->toBe($manifest['require'])
        ->and($prepared['autoload'])->toBe($manifest['autoload'])
        ->and($prepared['config'])->toBe($manifest['config']);
});

it('enforces the approved DBLayer package dependency ranges and optional integrations', function (): void {
    $manifest = dblayerReadReleaseEvidence(dirname(__DIR__, 2) . '/composer.json');
    expect($manifest['require'] ?? null)->toBe([
        'php' => '^8.4',
        'ext-filter' => '*',
        'ext-pdo' => '*',
        'infocyph/arraykit' => '^5.5',
        'infocyph/cachelayer' => '^4.3',
        'psr/log' => '^3.0.2',
    ])->and($manifest['require-dev'] ?? null)->toBe([
        'infocyph/intermix' => '^12.0',
        'infocyph/phpforge' => 'dev-main@dev',
        'infocyph/runwire' => '^5.0',
    ]);

    $suggest = $manifest['suggest'] ?? null;
    \PHPUnit\Framework\Assert::assertIsArray($suggest);
    expect(array_keys($suggest))->toBe([
        'ext-pcntl', 'ext-pdo_mysql', 'ext-pdo_pgsql', 'ext-pdo_sqlite', 'ext-pdo_sqlsrv', 'infocyph/intermix', 'infocyph/runwire',
    ]);
});
