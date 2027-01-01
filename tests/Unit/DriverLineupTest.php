<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\Driver\MariaDB\MariaDBCompiler;
use Infocyph\DBLayer\Driver\MariaDB\MariaDBDriver;
use Infocyph\DBLayer\Driver\MySQL\MySQLCompiler;
use Infocyph\DBLayer\Driver\MySQL\MySQLDriver;
use Infocyph\DBLayer\Driver\PostgreSQL\PostgreSQLDriver;
use Infocyph\DBLayer\Driver\SQLite\SQLiteDriver;
use Infocyph\DBLayer\Driver\SQLServer\SQLServerCompiler;
use Infocyph\DBLayer\Driver\SQLServer\SQLServerDriver;
use Infocyph\DBLayer\Driver\Support\DriverProfile;
use Infocyph\DBLayer\Driver\Support\DriverRegistry;
use Infocyph\DBLayer\Query\Core\QueryPayload;
use Infocyph\DBLayer\Query\Core\QueryType;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\SchemaGrammar;

it('keeps five built-in engines on distinct concrete pathways', function (): void {
    expect(DriverRegistry::resolve('mysql'))->toBeInstanceOf(MySQLDriver::class)
        ->and(DriverRegistry::resolve('mariadb'))->toBeInstanceOf(MariaDBDriver::class)
        ->and(DriverRegistry::resolve('pgsql'))->toBeInstanceOf(PostgreSQLDriver::class)
        ->and(DriverRegistry::resolve('mssql'))->toBeInstanceOf(SQLServerDriver::class)
        ->and(DriverRegistry::resolve('sqlite'))->toBeInstanceOf(SQLiteDriver::class)
        ->and(DriverRegistry::resolve('mysql'))->not->toBeInstanceOf(MariaDBDriver::class)
        ->and(DriverRegistry::resolve('mariadb'))->not->toBeInstanceOf(MySQLDriver::class);
});

it('initializes SQLite constraint enforcement on both physical connection roles', function (): void {
    $driver = new SQLiteDriver();
    $config = ConnectionConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:']);

    foreach ([false, true] as $readOnly) {
        $pdo = $driver->createPdo($config, $readOnly);
        $statement = $pdo->query('SELECT foreign_keys, ignore_check_constraints FROM pragma_foreign_keys CROSS JOIN pragma_ignore_check_constraints');
        \PHPUnit\Framework\Assert::assertInstanceOf(PDOStatement::class, $statement);
        try {
            $row = $statement->fetch(PDO::FETCH_NUM);
            \PHPUnit\Framework\Assert::assertIsArray($row);
            expect(dblayerTestInt($row[0] ?? null))->toBe(1)
                ->and(dblayerTestInt($row[1] ?? null))->toBe(0);
        } finally {
            $statement->closeCursor();
        }
    }
});

it('normalizes aliases without collapsing engine identity', function (): void {
    $maria = ConnectionConfig::fromArray(['driver' => 'mariadb', 'database' => 'app', 'username' => 'app']);
    $mssql = ConnectionConfig::fromArray(['driver' => 'sqlsrv', 'database' => 'app', 'username' => 'app']);
    $pgsql = ConnectionConfig::fromArray(['driver' => 'psql', 'database' => 'app', 'username' => 'app']);

    expect($maria->getDriver())->toBe('mariadb')
        ->and($mssql->getDriver())->toBe('mssql')
        ->and($pgsql->getDriver())->toBe('pgsql')
        ->and(DriverRegistry::resolve('pdo_mysql'))->toBeInstanceOf(MySQLDriver::class)
        ->and(DriverRegistry::resolve('pdo_pgsql'))->toBeInstanceOf(PostgreSQLDriver::class)
        ->and(DriverRegistry::resolve('pdo_sqlsrv'))->toBeInstanceOf(SQLServerDriver::class)
        ->and(DriverRegistry::resolve('pdo_sqlite'))->toBeInstanceOf(SQLiteDriver::class);
});

it('keeps MySQL and MariaDB upsert syntax vendor-specific', function (): void {
    $payload = new QueryPayload(QueryType::INSERT, 'users', [], [], [], [], [], [], null, null, [], null, null, [], [['id' => 1, 'email' => 'a@example.test']], [], insertMode: 'upsert', uniqueBy: ['id'], upsertUpdate: ['email']);
    $mysql = (new MySQLCompiler())->compile($payload)->sql;
    $maria = (new MariaDBCompiler())->compile($payload->with(['returning' => ['id']]))->sql;

    expect($mysql)->toContain('AS new_row ON DUPLICATE KEY UPDATE `email` = new_row.`email`')
        ->not->toContain('VALUES(`email`)')
        ->and($maria)->toContain('ON DUPLICATE KEY UPDATE `email` = VALUES(`email`)')
        ->toEndWith('RETURNING `id`');
});

it('compiles SQL Server TOP pagination locks MERGE and OUTPUT natively', function (): void {
    $compiler = new SQLServerCompiler();
    $select = new QueryPayload(QueryType::SELECT, 'users', ['id', 'email'], [], [], [], [], [], 25, null, [], null, null, []);
    $paged = $select->with(['limit' => 25, 'offset' => 50, 'orders' => [['column' => 'id', 'direction' => 'asc']]]);
    $locked = $select->with(['limit' => null, 'lock' => 'update']);
    $upsert = new QueryPayload(QueryType::INSERT, 'users', [], [], [], [], [], [], null, null, [], null, null, [], [['id' => 1, 'email' => 'a@example.test']], [], insertMode: 'upsert', uniqueBy: ['id'], upsertUpdate: ['email'], returning: ['id']);

    expect($compiler->compile($select)->sql)->toBe('SELECT TOP (25) [id], [email] FROM [users]')
        ->and($compiler->compile($paged)->sql)->toContain('ORDER BY [id] ASC OFFSET 50 ROWS FETCH NEXT 25 ROWS ONLY')
        ->and($compiler->compile($locked)->sql)->toContain('FROM [users] WITH (UPDLOCK, ROWLOCK)')
        ->and($compiler->compile($upsert)->sql)->toStartWith('MERGE INTO [users] WITH (HOLDLOCK)')->toContain('OUTPUT INSERTED.[id];');
});

it('declares SQL Server parameter and savepoint semantics explicitly', function (): void {
    expect((new SQLServerDriver())->maxBindParameters())->toBe(2100)
        ->and(DriverProfile::createSavepointSql('mssql', 'trans_1'))->toBe('SAVE TRANSACTION trans_1')
        ->and(DriverProfile::releaseSavepointSql('mssql', 'trans_1'))->toBeNull()
        ->and(DriverProfile::rollbackToSavepointSql('mssql', 'trans_1'))->toBe('ROLLBACK TRANSACTION trans_1');
});

it('parses PHPForge service DSNs without collapsing database identities', function (): void {
    expect(dblayerDsnOptions('mysql:host=127.0.0.1;port=3308;dbname=dblayer;charset=utf8mb4'))
        ->toMatchArray([
            'host' => '127.0.0.1',
            'port' => '3308',
            'dbname' => 'dblayer',
        ])
        ->and(dblayerDsnOptions('sqlsrv:Server=tcp:127.0.0.1,1433;TrustServerCertificate=1'))
        ->toMatchArray([
            'server' => 'tcp:127.0.0.1,1433',
            'trustservercertificate' => '1',
        ])
        ->and(dblayerMsSqlServer('tcp:127.0.0.1,1433'))
        ->toBe(['127.0.0.1', '1433']);
});

it('uses separate schema dialects for all five engines', function (): void {
    foreach (['mysql', 'mariadb', 'pgsql', 'mssql', 'sqlite'] as $driver) {
        $table = new Blueprint('users', true);
        $table->id();
        $table->string('name');
        $sql = (new SchemaGrammar($driver))->compile($table)[0];
        expect($sql)->not->toBe('');
    }
});

it('distinguishes deadlocks from unrelated failures through driver messages and native metadata', function (): void {
    $native = new PDOException('transaction conflict');
    $native->errorInfo = ['40P01', null, 'transaction conflict'];

    expect(DriverProfile::causedByDeadlock('mysql', new RuntimeException('Deadlock found when trying to get lock')))->toBeTrue()
        ->and(DriverProfile::causedByDeadlock('pgsql', $native))->toBeTrue()
        ->and(DriverProfile::causedByDeadlock('mysql', new RuntimeException('Connection refused')))->toBeFalse();
});

it('preserves validated qualified schema identifiers and rejects malformed segments', function (): void {
    expect(Blueprint::validatedIdentifier('tenant_1.items'))->toBe('tenant_1.items')
        ->and(Blueprint::validatedIdentifier('_items'))->toBe('_items');
    foreach (['items.', '.items', 'tenant..items', 'items name', "items\n", 'items;'] as $identifier) {
        expect(fn() => Blueprint::assertIdentifier($identifier))->toThrow(\Infocyph\DBLayer\Exceptions\SchemaException::class);
        expect(fn() => (new SchemaGrammar('mssql'))->compileDrop($identifier))->toThrow(\Infocyph\DBLayer\Exceptions\SchemaException::class);
    }
});

it('declares targeted conflict syntax separately from broad ignore and caches immutable driver metadata', function (string $name, bool $targeted): void {
    $driver = DriverRegistry::resolve($name);
    $caps = $driver->getCapabilities();
    $enabled = $caps->withReturning()->withUpsert()->withInsertIgnore()->withSavepoints()->withSchemas()->withJson()->withWindowFunctions();
    $disabled = $enabled->withReturning(false)->withUpsert(false)->withInsertIgnore(false)->withSavepoints(false)
        ->withSchemas(false)->withJson(false)->withWindowFunctions(false);
    expect($caps->supportsTargetedInsertConflict)->toBe($targeted)
        ->and($driver->getCapabilities())->toBe($caps)
        ->and($enabled->supportsTargetedInsertConflict)->toBe($targeted)
        ->and($disabled->supportsTargetedInsertConflict)->toBe($targeted)
        ->and($enabled->supportsStrictInsertClaim)->toBe($caps->supportsStrictInsertClaim)
        ->and($disabled->supportsStrictInsertClaim)->toBe($caps->supportsStrictInsertClaim)
        ->and(get_object_vars($enabled))->toBe([
            'supportsReturning' => true, 'supportsInsertIgnore' => true, 'supportsUpsert' => true,
            'supportsSavepoints' => true, 'supportsSchemas' => true, 'supportsJson' => true, 'supportsWindowFunctions' => true,
            'supportsTargetedInsertConflict' => $targeted, 'supportsStrictInsertClaim' => $caps->supportsStrictInsertClaim,
        ])
        ->and(get_object_vars($disabled))->toBe([
            'supportsReturning' => false, 'supportsInsertIgnore' => false, 'supportsUpsert' => false,
            'supportsSavepoints' => false, 'supportsSchemas' => false, 'supportsJson' => false, 'supportsWindowFunctions' => false,
            'supportsTargetedInsertConflict' => $targeted, 'supportsStrictInsertClaim' => $caps->supportsStrictInsertClaim,
        ]);
})->with([
    ['pgsql', true], ['sqlite', true], ['mysql', false], ['mariadb', false], ['mssql', true],
]);

it('compiles SQL Server claim candidates as locked conditional inserts without duplicate updates', function (): void {
    $payload = new QueryPayload(QueryType::INSERT, 'dbo.users', [], [], [], [], [], [], null, null, [], null, null, [], [['tenant_id' => 1, 'id' => 2, 'email' => 'a@example.test']], [], insertMode: 'claim', uniqueBy: ['tenant_id', 'id']);
    $compiled = (new SQLServerCompiler())->compile($payload);

    expect($compiled->claimTable)->toBe('dbo.users')
        ->and($compiled->sql)->toStartWith('INSERT INTO [dbo].[users] ([tenant_id], [id], [email]) OUTPUT INSERTED.[tenant_id] SELECT source.[tenant_id], source.[id], source.[email]')
        ->toContain('FROM (VALUES (?, ?, ?)) AS source ([tenant_id], [id], [email])')
        ->toContain('AS target WITH (UPDLOCK, HOLDLOCK)')
        ->toContain('target.[id] = source.[id]')
        ->not->toContain('MERGE')
        ->and($compiled->bindings)->toBe([1, 2, 'a@example.test'])
        ->and((new SQLServerDriver())->getCapabilities()->supportsTargetedInsertConflict)->toBeTrue()
        ->and($compiled->claimTarget)->toBe(['tenant_id' => 1, 'id' => 2]);
});

it('rejects invalid directly constructed claim payloads at the compiler boundary', function (): void {
    $payload = new QueryPayload(QueryType::INSERT, 'users', [], [], [], [], [], [], null, null, [], null, null, [], [['id' => 1, 'email' => 'a@example.test']], [], insertMode: 'claim', uniqueBy: ['id']);
    foreach ([new SQLServerCompiler(), (new SQLiteDriver())->createCompiler(), (new PostgreSQLDriver())->createCompiler()] as $compiler) {
        expect(fn() => $compiler->compile($payload->with(['insertRows' => [['id' => 1], ['id' => 2]]])))->toThrow(LogicException::class);
        expect(fn() => $compiler->compile($payload->with(['uniqueBy' => ['id', 'id']])))->toThrow(LogicException::class);
        expect(fn() => $compiler->compile($payload->with(['uniqueBy' => ['missing']])))->toThrow(LogicException::class);
        expect(fn() => $compiler->compile($payload->with(['upsertUpdate' => ['email']])))->toThrow(LogicException::class);
        expect(fn() => $compiler->compile($payload->with(['returning' => ['id']])))->toThrow(LogicException::class);
    }
});

it('distinguishes native insert and upsert returning version support', function (string $driver, string $version, bool $upsert, bool $supported): void {
    expect(DriverProfile::supportsNativeInsertReturning($driver, $version, $upsert))->toBe($supported);
})->with([
    ['sqlite', '3.34.1', false, false], ['sqlite', '3.35.0', true, true],
    ['mariadb', '10.4.34-MariaDB', false, false], ['mariadb', '5.5.5-10.5.0-MariaDB', true, true],
    ['pgsql', '9.4.26', true, false], ['pgsql', '9.5.0', true, true], ['pgsql', '8.2.0', false, true],
    ['mssql', '09.00.5000', true, false], ['mssql', '10.00.1600', true, true],
    ['mysql', '8.4.0', false, false], ['sqlite', 'unknown', false, false],
]);
