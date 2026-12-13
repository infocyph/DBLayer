<?php

declare(strict_types=1);

use Infocyph\DBLayer\Query\Core\QueryPayload;
use Infocyph\DBLayer\Query\Core\QueryType;
use Infocyph\DBLayer\Query\Core\WindowExpression;
use Infocyph\DBLayer\Query\Expression;

/**
 * @param list<string|Expression> $columns
 * @param list<array<string,mixed>> $wheres
 * @param list<array<string,mixed>|object> $joins
 * @param list<array{query:QueryPayload,all:bool}> $unions
 * @param list<array{name:string,query:string|QueryPayload,recursive:bool}> $ctes
 * @param list<mixed> $bindings
 * @throws \LogicException
 */
function planV2QueryPayload(
    array $columns = ['id'],
    array $wheres = [],
    array $joins = [],
    array $unions = [],
    array $ctes = [],
    array $bindings = [],
    ?QueryPayload $sourceQuery = null,
    ?string $tableAlias = null,
): QueryPayload {
    return new QueryPayload(
        type: QueryType::SELECT,
        table: $sourceQuery === null ? 'users' : null,
        columns: $columns,
        wheres: $wheres,
        joins: $joins,
        groups: [],
        havings: [],
        orders: [],
        limit: null,
        offset: null,
        unions: $unions,
        lock: null,
        aggregate: null,
        bindings: $bindings,
        ctes: $ctes,
        tableAlias: $tableAlias,
        sourceQuery: $sourceQuery,
    );
}

it('derives raw provenance recursively from every structured child shape', function (): void {
    $rawChild = planV2QueryPayload(columns: [new Expression('count(*)')]);

    $payloads = [
        planV2QueryPayload(sourceQuery: $rawChild, tableAlias: 'source_users'),
        planV2QueryPayload(wheres: [['type' => 'exists', 'query' => $rawChild]]),
        planV2QueryPayload(joins: [['type' => 'inner', 'subquery' => true, 'query' => $rawChild]]),
        planV2QueryPayload(unions: [['query' => $rawChild, 'all' => false]]),
        planV2QueryPayload(ctes: [['name' => 'active_users', 'query' => $rawChild, 'recursive' => false]]),
        planV2QueryPayload(ctes: [['name' => 'active_users', 'query' => 'select * from users', 'recursive' => false]]),
        planV2QueryPayload(wheres: [['type' => 'nested', 'conditions' => [['type' => 'raw', 'sql' => '1 = 1']]]]),
    ];

    foreach ($payloads as $payload) {
        expect($payload->containsRawFragments)->toBeTrue();
    }
});

it('rejects malformed internal collection shapes instead of changing their semantics', function (): void {
    // Invoke with malformed shapes that intentionally violate the static contract.
    $factory = new ReflectionFunction(planV2QueryPayload(...));
    expect(static fn(): mixed => $factory->invokeArgs(['columns' => ['selected' => 'id']]))
        ->toThrow(\LogicException::class, 'columns must be a list')
        ->and(static fn(): mixed => $factory->invokeArgs(['wheres' => [[0 => 'invalid']]]))
        ->toThrow(\LogicException::class, 'associative components must use string keys')
        ->and(static fn(): mixed => $factory->invokeArgs(['bindings' => ['named' => 1]]))
        ->toThrow(\LogicException::class, 'bindings must be a list')
        ->and(static fn(): mixed => $factory->invokeArgs(['ctes' => [[
            'name' => 'invalid_cte',
            'query' => 'select 1',
            'recursive' => 1,
        ]]]))
        ->toThrow(\LogicException::class, 'recursive flag must be boolean');
});

it('allows nullable fields to be explicitly cleared with with', function (): void {
    $payload = planV2QueryPayload()->with([
        'limit' => 10,
        'offset' => 5,
        'lock' => 'for update',
        'aggregate' => ['function' => 'count', 'column' => '*'],
        'tableAlias' => 'users_alias',
    ]);

    $cleared = $payload->with([
        'limit' => null,
        'offset' => null,
        'lock' => null,
        'aggregate' => null,
        'tableAlias' => null,
    ]);

    expect($cleared->limit)->toBeNull()
        ->and($cleared->offset)->toBeNull()
        ->and($cleared->lock)->toBeNull()
        ->and($cleared->aggregate)->toBeNull()
        ->and($cleared->tableAlias)->toBeNull();
});

it('retains bound data separately from raw WHERE syntax during payload normalization', function (): void {
    $value = "x' OR 1=1 --";
    $payload = planV2QueryPayload(
        wheres: [
            ['type' => 'basic', 'column' => 'id', 'operator' => '=', 'value' => $value],
            ['type' => 'raw', 'sql' => '1 = 1'],
        ],
        bindings: [$value],
    );
    $compiled = (new \Infocyph\DBLayer\Driver\SQLite\SQLiteCompiler())->compile($payload);

    expect($payload->wheres[0]['value'])->toBe($value)
        ->and($compiled->bindings)->toBe([$value])
        ->and($compiled->sql)->not->toContain($value)
        ->and($compiled->sql)->toContain('1 = 1');
});

it('validates overridden payload components at the constructor boundary', function (): void {
    $payload = planV2QueryPayload(bindings: [1, 'two']);
    $updated = $payload->with(['bindings' => [3, 'four'], 'limit' => 5]);
    expect($payload->bindings)->toBe([1, 'two'])
        ->and($updated->bindings)->toBe([3, 'four'])
        ->and($updated->limit)->toBe(5);

    $with = new ReflectionMethod($payload, 'with');
    expect(fn(): mixed => $with->invoke($payload, ['bindings' => ['named' => 1]]))
        ->toThrow(LogicException::class, 'bindings must be a list');
});

it('rejects arbitrary operator syntax in direct structured compiler payloads', function (): void {
    $compiler = new \Infocyph\DBLayer\Driver\SQLite\SQLiteCompiler();
    $invalid = '= 1 OR 1=1 --';
    $payload = planV2QueryPayload(wheres: [['type' => 'basic', 'column' => 'id', 'operator' => $invalid]], bindings: [1]);
    expect(fn() => $compiler->compile($payload))->toThrow(LogicException::class, 'Unsupported structured comparison operator.')
        ->and(fn() => $compiler->compile(planV2QueryPayload()->with(['havings' => [['column' => 'id', 'operator' => $invalid]], 'bindings' => [1]])))
        ->toThrow(LogicException::class, 'Unsupported structured comparison operator.')
        ->and(fn() => $compiler->compile(planV2QueryPayload(joins: [['type' => 'inner', 'table' => 'other', 'first' => 'users.id', 'operator' => $invalid, 'second' => 'other.id']])))
        ->toThrow(LogicException::class, 'Unsupported structured comparison operator.');
});

it('escapes delimiter characters in direct structured identifier components', function (): void {
    $sqlite = new \Infocyph\DBLayer\Driver\SQLite\SQLiteCompiler();
    $postgres = new \Infocyph\DBLayer\Driver\PostgreSQL\PostgreSQLCompiler();
    $mysql = new \Infocyph\DBLayer\Driver\MySQL\MySQLCompiler();
    $mariadb = new \Infocyph\DBLayer\Driver\MariaDB\MariaDBCompiler();
    $sqlserver = new \Infocyph\DBLayer\Driver\SQLServer\SQLServerCompiler();

    expect($sqlite->compile(planV2QueryPayload(columns: ['users.a"b']))->sql)->toBe('SELECT "users"."a""b" FROM "users"')
        ->and($postgres->compile(planV2QueryPayload(columns: ['users.a"b']))->sql)->toBe('SELECT "users"."a""b" FROM "users"')
        ->and($mysql->compile(planV2QueryPayload(columns: ['users.a`b']))->sql)->toBe('SELECT `users`.`a``b` FROM `users`')
        ->and($mariadb->compile(planV2QueryPayload(columns: ['users.a`b']))->sql)->toBe('SELECT `users`.`a``b` FROM `users`')
        ->and($sqlserver->compile(planV2QueryPayload(columns: ['users.a]b']))->sql)->toBe('SELECT [users].[a]]b] FROM [users]');
});

it('preserves wildcard selection and identifier escaping on simple and qualified paths', function (): void {
    $sqlite = new \Infocyph\DBLayer\Driver\SQLite\SQLiteCompiler();
    $postgres = new \Infocyph\DBLayer\Driver\PostgreSQL\PostgreSQLCompiler();
    $mysql = new \Infocyph\DBLayer\Driver\MySQL\MySQLCompiler();
    $mariadb = new \Infocyph\DBLayer\Driver\MariaDB\MariaDBCompiler();

    foreach ([$sqlite, $postgres] as $compiler) {
        expect($compiler->compile(planV2QueryPayload(columns: ['a"b']))->sql)
            ->toBe('SELECT "a""b" FROM "users"')
            ->and($compiler->compile(planV2QueryPayload(columns: ['*'])->with(['distinct' => true]))->sql)
            ->toBe('SELECT DISTINCT * FROM "users"');
        $compiler->setTablePrefix('app_');
        expect($compiler->compile(planV2QueryPayload(columns: ['users.*']))->sql)
            ->toBe('SELECT "app_users".* FROM "app_users"')
            ->and($compiler->compile(planV2QueryPayload()->with(['table' => 'public.users']))->sql)
            ->toBe('SELECT "id" FROM "public"."users"');
    }

    foreach ([$mysql, $mariadb] as $compiler) {
        expect($compiler->compile(planV2QueryPayload(columns: ['a`b']))->sql)
            ->toBe('SELECT `a``b` FROM `users`')
            ->and($compiler->compile(planV2QueryPayload(columns: ['*'])->with(['distinct' => true]))->sql)
            ->toBe('SELECT DISTINCT * FROM `users`');
    }
});

it('requires explicit raw expressions for nonstandard direct window functions', function (): void {
    expect(fn() => new WindowExpression('sum(amount)', 'total', [], []))
        ->toThrow(LogicException::class, 'supported parameterless window function');

    $compiler = new \Infocyph\DBLayer\Driver\SQLite\SQLiteCompiler();
    $raw = new WindowExpression(new Expression('sum(amount)'), 'total', [], []);
    $payload = planV2QueryPayload()->with(['columns' => [$raw]]);
    expect($payload->containsRawFragments)->toBeTrue()
        ->and($compiler->compile($payload)->sql)->toContain('sum(amount) OVER ()');

    $structured = new WindowExpression('ROW_NUMBER()', 'row_num', [], []);
    $structuredPayload = planV2QueryPayload()->with(['columns' => [$structured]]);
    expect($structuredPayload->containsRawFragments)->toBeFalse()
        ->and($compiler->compile($structuredPayload)->sql)->toContain('ROW_NUMBER() OVER ()');
});

it('rejects non-identifier function syntax in direct aggregate payloads', function (): void {
    $payload = planV2QueryPayload();
    expect(fn() => $payload->with(['aggregate' => ['function' => 'COUNT(id)', 'column' => 'id']]))
        ->toThrow(LogicException::class, 'plain SQL function identifier');

    $compiler = new \Infocyph\DBLayer\Driver\SQLite\SQLiteCompiler();
    expect($compiler->compile($payload->with(['aggregate' => ['function' => 'count', 'column' => '*']]))->sql)
        ->toBe('SELECT COUNT(*) AS aggregate FROM "users"')
        ->and($compiler->compile($payload->with(['aggregate' => ['function' => 'custom_agg', 'column' => 'id']]))->sql)
        ->toBe('SELECT CUSTOM_AGG("id") AS aggregate FROM "users"');
});

it('preserves predicate snapshots and placeholder bindings when a payload is copied or overridden', function (): void {
    $wheres = [
        ['type' => 'basic', 'column' => 'id', 'value' => null],
        ['type' => 'in', 'column' => 'id', 'values' => [2, 3]],
        ['type' => 'between', 'column' => 'id', 'values' => [1, 4]],
        ['type' => 'raw', 'sql' => '1 = 1'],
    ];
    $payload = planV2QueryPayload(wheres: $wheres, bindings: [null, 2, 3, 1, 4]);
    $copy = $payload->with(['limit' => 5]);
    $replacement = $copy->with([
        'wheres' => [['type' => 'in', 'column' => 'id', 'values' => []]],
        'bindings' => [],
    ]);
    $compiler = new \Infocyph\DBLayer\Driver\SQLite\SQLiteCompiler();

    expect($copy->wheres)->toBe($wheres)
        ->and($copy->bindings)->toBe([null, 2, 3, 1, 4])
        ->and($copy->containsRawFragments)->toBeTrue()
        ->and($compiler->compile($copy)->sql)->toContain('IN (?, ?)')
        ->and($replacement->wheres[0]['values'])->toBe([])
        ->and($compiler->compile($replacement)->sql)->toContain('0 = 1');
});

it('rejects SQL expressions as structured mutation table and column identifiers', function (): void {
    $compilers = [
        new \Infocyph\DBLayer\Driver\SQLite\SQLiteCompiler(),
        new \Infocyph\DBLayer\Driver\PostgreSQL\PostgreSQLCompiler(),
        new \Infocyph\DBLayer\Driver\MySQL\MySQLCompiler(),
        new \Infocyph\DBLayer\Driver\MariaDB\MariaDBCompiler(),
        new \Infocyph\DBLayer\Driver\SQLServer\SQLServerCompiler(),
    ];
    $payload = planV2QueryPayload();
    foreach ($compilers as $compiler) {
        expect(fn() => $compiler->compile($payload->with(['type' => QueryType::INSERT, 'insertRows' => [['lower(id)' => 1]]])))
            ->toThrow(LogicException::class, 'plain qualified identifier')
            ->and(fn() => $compiler->compile($payload->with(['type' => QueryType::UPDATE, 'updateValues' => ['id + 1' => 1]])))
            ->toThrow(LogicException::class, 'plain qualified identifier')
            ->and(fn() => $compiler->compile($payload->with(['type' => QueryType::INSERT, 'table' => 'users as u', 'insertRows' => [['id' => 1]]])))
            ->toThrow(LogicException::class, 'plain qualified identifier');

        $value = "x' OR 1=1 --";
        $insert = $compiler->compile($payload->with(['type' => QueryType::INSERT, 'insertRows' => [['name' => $value]]]));
        expect($insert->sql)->not->toContain($value)
            ->and($insert->bindings)->toBe([$value]);
    }
});

it('requires explicit raw SQL for expression-shaped structured predicate columns', function (): void {
    $compilers = [
        new \Infocyph\DBLayer\Driver\SQLite\SQLiteCompiler(),
        new \Infocyph\DBLayer\Driver\PostgreSQL\PostgreSQLCompiler(),
        new \Infocyph\DBLayer\Driver\MySQL\MySQLCompiler(),
        new \Infocyph\DBLayer\Driver\MariaDB\MariaDBCompiler(),
        new \Infocyph\DBLayer\Driver\SQLServer\SQLServerCompiler(),
    ];
    foreach ($compilers as $compiler) {
        $payload = planV2QueryPayload(wheres: [['type' => 'basic', 'column' => 'lower(name)', 'operator' => '=']], bindings: ['alice']);
        expect(fn() => $compiler->compile($payload))
            ->toThrow(LogicException::class, 'plain qualified identifier')
            ->and(fn() => $compiler->compile(planV2QueryPayload()->with(['havings' => [['column' => 'count(id)', 'operator' => '>']], 'bindings' => [1]])))
            ->toThrow(LogicException::class, 'plain qualified identifier')
            ->and(fn() => $compiler->compile(planV2QueryPayload(joins: [['type' => 'inner', 'table' => 'other', 'first' => 'lower(users.name)', 'operator' => '=', 'second' => 'other.name']])))
            ->toThrow(LogicException::class, 'plain qualified identifier');

        $raw = $compiler->compile(planV2QueryPayload(wheres: [['type' => 'raw', 'sql' => 'lower(name) = ?']], bindings: ['alice']));
        expect($raw->sql)->toContain('lower(name) = ?')
            ->and($raw->bindings)->toBe(['alice'])
            ->and($raw->containsRawFragments)->toBeTrue();
    }
});

it('requires string SQL in direct raw WHERE components without coercing bound data', function (): void {
    $compiler = new \Infocyph\DBLayer\Driver\SQLite\SQLiteCompiler();
    foreach ([null, false, 1, [], '   '] as $invalid) {
        $payload = planV2QueryPayload(wheres: [['type' => 'raw', 'sql' => $invalid]]);
        expect(fn() => $compiler->compile($payload))
            ->toThrow(LogicException::class, 'non-empty SQL string');
    }

    $payload = planV2QueryPayload(wheres: [['type' => 'raw', 'sql' => 'id = ?']], bindings: [1]);
    $compiled = $compiler->compile($payload);
    expect($compiled->sql)->toContain('id = ?')
        ->and($compiled->bindings)->toBe([1])
        ->and($compiled->containsRawFragments)->toBeTrue();
});

it('does not classify bound arrays as executable raw SQL provenance', function (): void {
    $data = ['type' => 'raw', 'sql' => 'developer-shaped data'];
    $payload = planV2QueryPayload(
        wheres: [
            ['type' => 'basic', 'column' => 'id', 'value' => $data],
            ['type' => 'in', 'column' => 'id', 'values' => [$data]],
        ],
        bindings: [$data, $data],
    );

    expect($payload->containsRawFragments)->toBeFalse()
        ->and($payload->wheres[0]['value'])->toBe($data)
        ->and($payload->bindings)->toBe([$data, $data])
        ->and($payload->with(['wheres' => [['type' => 'raw', 'sql' => 'id = ?']], 'bindings' => [1]])->containsRawFragments)->toBeTrue();
});

it('retains direct raw WHERE rows and their ordering across payload clones and overrides', function (): void {
    $wheres = [
        ['type' => 'basic', 'column' => 'id', 'operator' => '=', 'value' => 1],
        ['type' => 'raw', 'sql' => 'id > ?', 'boolean' => 'or'],
        ['type' => 'raw', 'sql' => 'id < ?', 'boolean' => 'and'],
    ];
    $payload = planV2QueryPayload(wheres: $wheres, bindings: [1, 2, 4]);
    $compiler = new \Infocyph\DBLayer\Driver\SQLite\SQLiteCompiler();
    $copy = $payload->with(['limit' => 5]);
    $replacement = $copy->with([
        'wheres' => [['type' => 'raw', 'sql' => 'id <> ?']],
        'bindings' => [3],
    ]);
    expect($copy->wheres)->toBe($wheres)
        ->and($compiler->compile($copy)->sql)->toContain('OR id > ? AND id < ?')
        ->and($compiler->compile($copy)->bindings)->toBe([1, 2, 4])
        ->and($compiler->compile($replacement)->sql)->toContain('WHERE id <> ?')
        ->and($compiler->compile($replacement)->bindings)->toBe([3])
        ->and($compiler->compile($copy->with(['wheres' => [], 'bindings' => []]))->sql)->not->toContain('WHERE');
});

it('detaches validated wildcard and explicit projection lists from caller references', function (): void {
    $column = '*';
    $payload = planV2QueryPayload(columns: [&$column]);
    $column = 'id';
    $explicit = planV2QueryPayload(columns: [&$column]);
    $column = 'name';

    expect($column)->toBe('name')
        ->and($payload->columns)->toBe(['*'])
        ->and($explicit->columns)->toBe(['id'])
        ->and($payload->containsRawFragments)->toBeFalse();
});

it('separates explicit raw FROM sources from structured table identifiers', function (): void {
    $compiler = new \Infocyph\DBLayer\Driver\SQLite\SQLiteCompiler();
    $compiler->setTablePrefix('app_');
    $payload = planV2QueryPayload()->with([
        'table' => null,
        'tableAlias' => 'source_rows',
        'rawSource' => 'select id from app_users where id > ?',
        'bindings' => [1],
    ]);
    $compiled = $compiler->compile($payload->with(['limit' => 5]));
    expect($compiled->containsRawFragments)->toBeTrue()
        ->and($compiled->bindings)->toBe([1])
        ->and($compiled->sql)->toContain('FROM (select id from app_users where id > ?) AS "source_rows"')
        ->and($compiler->compile(planV2QueryPayload()->with(['table' => 'users']))->sql)->toContain('FROM "app_users"');

    foreach (['(SELECT id FROM users) AS x', 'users; DROP TABLE users', 'users JOIN other'] as $invalid) {
        expect(fn() => $compiler->compile(planV2QueryPayload()->with(['table' => $invalid])))
            ->toThrow(LogicException::class, 'plain qualified identifier')
            ->and(fn() => $compiler->compile(planV2QueryPayload()->with(['table' => $invalid, 'type' => QueryType::DELETE])))
            ->toThrow(LogicException::class, 'plain qualified identifier');
    }
    expect(fn() => $payload->with(['type' => QueryType::DELETE]))->toThrow(LogicException::class, 'raw source')
        ->and(fn() => $payload->with(['table' => 'users']))->toThrow(LogicException::class, 'raw source');
});
