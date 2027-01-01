<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Repository\TableRepository;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\RuntimeContext;

$mode = $argv[1] ?? '';
$lane = $argv[2] ?? '';
$optional = match ($lane) {
    'core' => [],
    'intermix' => ['infocyph/intermix' => '^12.0'],
    'runwire' => ['infocyph/runwire' => '^5.0'],
    'combined' => ['infocyph/intermix' => '^12.0', 'infocyph/runwire' => '^5.0'],
    default => throw new InvalidArgumentException('Unknown DBLayer package lane.'),
};
if ($mode === 'manifest') {
    fwrite(STDOUT, json_encode([
        'name' => 'dblayer-test/' . $lane,
        'version' => '1.0.0',
        'require' => ['infocyph/dblayer' => '7.0.0'] + $optional,
        'repositories' => [[
            'type' => 'path',
            'url' => '../archive',
            'options' => ['symlink' => false, 'versions' => ['infocyph/dblayer' => '7.0.0']],
        ]],
    ], JSON_THROW_ON_ERROR));

    return;
}
if ($mode !== 'smoke') {
    throw new InvalidArgumentException('Unknown DBLayer package operation.');
}

/** @property-read string $label */
final class PackagedRow extends TableRepository
{
    protected static ?string $connection = 'package';

    protected static string $table = 'fixture';
}

$hasInterMix = isset($optional['infocyph/intermix']);
$hasRunwire = isset($optional['infocyph/runwire']);
if (class_exists(ContainerBuilder::class) !== $hasInterMix
    || class_exists(RuntimeContext::class) !== $hasRunwire
    || InstalledVersions::isInstalled('infocyph/phpforge')) {
    throw new RuntimeException('The installed package lane has unexpected optional dependencies.');
}

DB::addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'package');
$connection = DB::connection('package');
$connection->statement('create table fixture (id integer primary key, label text not null)');
$connection->table('fixture')->insert(['id' => 0, 'label' => 'zero']);
$read = static function () use ($connection, $hasInterMix): mixed {
    if ($hasInterMix) {
        return new ContainerBuilder()->enableAutoBind()->build()->invoke(
            static fn(PackagedRow $row): mixed => $row->label,
            ['row' => '0'],
        );
    }

    return $connection->table('fixture')->where('id', 0)->value('label');
};

if ($hasRunwire) {
    $runtime = RuntimeContext::standalone();
    $result = $connection->withRunwire($runtime, $read, RequestContext::create($runtime));
} else {
    $result = $read();
}
if ($result !== 'zero') {
    throw new RuntimeException('The installed DBLayer package returned an unexpected result.');
}

fwrite(STDOUT, $lane . " package smoke passed.\n");
