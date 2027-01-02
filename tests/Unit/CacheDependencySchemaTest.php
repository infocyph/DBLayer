<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\CacheLayer\Cache\Cache;

/**
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \InvalidArgumentException
 */
function dblayerSchemaCacheConnection(string $schema, string $deployment = ''): Connection
{
    return new Connection(ConnectionConfig::fromArray([
        'driver' => 'pgsql',
        'database' => 'shared',
        'username' => 'test',
        'host' => '127.0.0.1',
        'schema' => $schema,
        'cache_dependency_scope' => $deployment === '' ? null : $deployment,
    ]), 'shared');
}

it('shares qualified physical dependencies across default schemas while isolating result visibility', function (): void {
    $first = dblayerSchemaCacheConnection('tenant_a');
    $second = dblayerSchemaCacheConnection('tenant_b');

    expect($first->cacheTableTag('public.items'))->toBe($second->cacheTableTag('public.items'))
        ->and($first->cacheScopeFingerprint())->not->toBe($second->cacheScopeFingerprint())
        ->and($first->cacheTableTag('items'))->toBe($second->cacheTableTag('tenant_a.items'))
        ->and($first->cacheTableTag('items'))->not->toBe($second->cacheTableTag('items'));
});

it('preserves explicit deployment isolation for qualified tables', function (): void {
    $first = dblayerSchemaCacheConnection('tenant_a', 'deployment-a');
    $second = dblayerSchemaCacheConnection('tenant_a', 'deployment-b');

    expect($first->cacheTableTag('public.items'))->not->toBe($second->cacheTableTag('public.items'))
        ->and($first->cacheScopeFingerprint())->not->toBe($second->cacheScopeFingerprint());
});

it('does not reuse warm result entries carrying an older dependency identity', function (bool $qualified): void {
    $file = tempnam(sys_get_temp_dir(), 'dblayer-cache-upgrade-');
    \PHPUnit\Framework\Assert::assertIsString($file);
    $config = ConnectionConfig::fromArray(['driver' => 'sqlite', 'database' => $file]);
    $legacy = new Connection($config, 'cache-upgrade');
    $current = new Connection($config, 'cache-upgrade');
    $table = $qualified ? 'main.items' : 'items';
    if ($qualified) {
        $dependency = $current->cacheDependencyFingerprint();
        $scope = hash('sha3-256', implode("\0", ['v4', $dependency, 'cache-upgrade', 'sqlite', $file, '', '', '', '']));
        new ReflectionProperty(Connection::class, 'cacheTableTagMemo')->setValue($legacy, [
            $table => 'db.' . $dependency . '.table.' . hash('xxh3', $table),
        ]);
    } else {
        $scope = hash('sha256', implode("\0", ['v2', 'cache-upgrade', 'sqlite', $file, '', '', '', '']));
        $dependency = hash('sha256', implode("\0", ['v1', 'cache-upgrade', 'sqlite', $file, '', '', '']));
        new ReflectionProperty(Connection::class, 'cacheDependencyFingerprintMemo')->setValue($legacy, substr($dependency, 0, 32));
    }
    new ReflectionProperty(Connection::class, 'cacheScopeFingerprintMemo')->setValue($legacy, substr($scope, 0, 32));
    $cache = Cache::memory('cache-upgrade-' . bin2hex(random_bytes(4)));
    $legacy->setQueryCache($cache);
    $current->setQueryCache($cache);
    try {
        $legacy->statement('create table items (id integer primary key, value text)');
        $legacy->table('items')->insert(['id' => 1, 'value' => 'old']);
        expect($legacy->table($table)->cacheFor(60)->first()['value'] ?? null)->toBe('old');
        $current->table('items')->where('id', '=', 1)->update(['value' => 'new']);

        expect($legacy->table($table)->cacheFor(60)->first()['value'] ?? null)->toBe('old')
            ->and($current->table($table)->cacheFor(60)->first()['value'] ?? null)->toBe('new');
    } finally {
        $legacy->disconnect();
        $current->disconnect();
        unlink($file);
    }
})->with(['legacy dependency version' => [false], 'qualified SQLite table tag' => [true]]);

it('isolates shared cached rows across distinct dependency scopes with otherwise identical connection identity', function (): void {
    $cache = Cache::memory('cache-deployment-' . bin2hex(random_bytes(4)));
    $first = new Connection(ConnectionConfig::fromArray([
        'driver' => 'sqlite',
        'database' => ':memory:',
        'cache_dependency_scope' => 'deployment-a',
    ]), 'shared');
    $second = new Connection($first->getConfig()->with('cache_dependency_scope', 'deployment-b'), 'shared');
    $first->setQueryCache($cache);
    $second->setQueryCache($cache);
    try {
        foreach ([[$first, 'first'], [$second, 'second']] as [$connection, $value]) {
            $connection->statement('create table items (id integer primary key, value text)');
            $connection->table('items')->insert(['id' => 1, 'value' => $value]);
        }
        expect($first->table('items')->cacheFor(60)->first()['value'] ?? null)->toBe('first')
            ->and($second->table('items')->cacheFor(60)->first()['value'] ?? null)->toBe('second');
        $first->table('items')->where('id', '=', 1)->update(['value' => 'changed']);
        expect($first->table('items')->cacheFor(60)->first()['value'] ?? null)->toBe('changed')
            ->and($second->table('items')->cacheFor(60)->first()['value'] ?? null)->toBe('second');
    } finally {
        $first->disconnect();
        $second->disconnect();
    }
});

it('uses the versioned SHA3 result scope while preserving the dependency digest contract', function (): void {
    $connection = dblayerSchemaCacheConnection('tenant_a', 'deployment-a');
    $dependency = substr(hash('sha256', implode("\0", [
        'v3', 'deployment-a', 'pgsql', 'shared', '',
    ])), 0, 32);
    expect($connection->cacheDependencyFingerprint())->toBe($dependency)
        ->and($connection->cacheScopeFingerprint())->toBe(substr(hash('sha3-256', implode("\0", [
            'v6', $dependency, 'shared', 'pgsql', 'shared', '', implode("\0", ['127.0.0.1', '5432', '']), 'tenant_a', 'test', '',
        ])), 0, 32));
});
