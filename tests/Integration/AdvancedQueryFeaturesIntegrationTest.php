<?php

declare(strict_types=1);

use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Events\Events;
use Infocyph\DBLayer\Exceptions\QueryException;
use Infocyph\DBLayer\Query\JoinClause;
use Infocyph\DBLayer\Query\QueryBuilder;

it('compiles structured source and join aliases without raw identifier strings', function (string $driver): void {
    $connection = 'structured_aliases_' . $driver;
    dblayerAddConnectionForDriver($driver, $connection);
    $schemaDriver = dblayerConnectionDriver($connection);
    $users = dblayerTable('alias_users');
    $orders = dblayerTable('alias_orders');

    DB::statement(sprintf('create table %s (%s, name %s)', $users, dblayerAutoIncrementPrimaryKey($schemaDriver), dblayerStringType($schemaDriver)), [], $connection);
    DB::statement(sprintf('create table %s (%s, user_id integer not null)', $orders, dblayerAutoIncrementPrimaryKey($schemaDriver)), [], $connection);
    DB::table($users, $connection)->insert(['name' => 'Alice']);
    DB::table($orders, $connection)->insert(['user_id' => 1]);

    $query = DB::table($orders, $connection)
        ->as('o')
        ->joinAs($users, 'u', 'o.user_id', '=', 'u.id')
        ->addSelectAs('o.id', 'order_id')
        ->addSelectAs('u.name', 'user_name');
    [$identifierOpen, $identifierClose] = match ($schemaDriver) {
        'mysql', 'mariadb' => ['`', '`'],
        'mssql' => ['[', ']'],
        default => ['"', '"'],
    };

    expect($query->toSql())
        ->toContain(" AS {$identifierOpen}o{$identifierClose}")
        ->toContain(" AS {$identifierOpen}u{$identifierClose}")
        ->and($query->get())->toBe([['order_id' => 1, 'user_name' => 'Alice']]);

    expect(fn() => DB::table($orders . ' as o', $connection))
        ->toThrow(QueryException::class);
})->with('dblayer_drivers');

it('supports CTEs and subquery sources', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'advanced_query_features');
    $schemaDriver = dblayerConnectionDriver('advanced_query_features');
    $table = dblayerTable('orders');

    DB::statement(
        sprintf(
            'create table %s (%s, amount integer)',
            $table,
            dblayerAutoIncrementPrimaryKey($schemaDriver),
        ),
        [],
        'advanced_query_features',
    );
    DB::statement(sprintf('insert into %s (amount) values (5), (15), (25)', $table), [], 'advanced_query_features');

    $rows = DB::table($table, 'advanced_query_features')
        ->with('big_orders', static function ($query) use ($table): void {
            $query->from($table)->select('id', 'amount')->where('amount', '>', 10);
        })
        ->from('big_orders')
        ->selectRaw('sum(amount) as total_amount')
        ->get();

    expect(dblayerTestInt($rows[0]['total_amount'] ?? null))->toBe(40);

    $fromSubRows = DB::table($table, 'advanced_query_features')
        ->fromSub(static function ($query) use ($table): void {
            $query->from($table)->select('id', 'amount')->where('amount', '>=', 15);
        }, 'filtered')
        ->selectRaw('count(*) as c')
        ->get();

    expect(dblayerTestInt($fromSubRows[0]['c'] ?? null))->toBe(2);
})->with('dblayer_drivers');

it('supports window-function select helper', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'advanced_window_features');
    $schemaDriver = dblayerConnectionDriver('advanced_window_features');
    $table = dblayerTable('events');

    DB::statement(
        sprintf(
            'create table %s (%s, tenant_id integer not null, payload %s)',
            $table,
            dblayerAutoIncrementPrimaryKey($schemaDriver),
            dblayerStringType($schemaDriver),
        ),
        [],
        'advanced_window_features',
    );
    DB::statement(
        sprintf("insert into %s (tenant_id, payload) values (1, 'a'), (1, 'b'), (2, 'c')", $table),
        [],
        'advanced_window_features',
    );

    $rows = DB::table($table, 'advanced_window_features')
        ->select('id', 'tenant_id')
        ->selectWindow('row_number()', 'row_num', ['tenant_id'], ['id asc'])
        ->orderBy('id')
        ->get();

    expect($rows)->toHaveCount(3);
    expect(dblayerTestInt($rows[0]['row_num'] ?? null))->toBe(1);
    expect(dblayerTestInt($rows[1]['row_num'] ?? null))->toBe(2);
    expect(dblayerTestInt($rows[2]['row_num'] ?? null))->toBe(1);
})->with('dblayer_drivers');

it('supports upsertReturning fallback semantics', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'advanced_upsert_returning');
    $schemaDriver = dblayerConnectionDriver('advanced_upsert_returning');
    $table = dblayerTable('users');

    DB::statement(
        sprintf(
            'create table %s (%s, email %s not null unique, name %s not null)',
            $table,
            dblayerAutoIncrementPrimaryKey($schemaDriver),
            dblayerStringType($schemaDriver, 191),
            dblayerStringType($schemaDriver),
        ),
        [],
        'advanced_upsert_returning',
    );

    $returned = DB::table($table, 'advanced_upsert_returning')
        ->upsertReturning(
            [
                'email' => 'alice@example.test',
                'name' => 'Alice',
            ],
            ['email'],
            ['name'],
            ['email', 'name'],
        );

    expect($returned)->toHaveCount(1);
    expect($returned[0]['email'] ?? null)->toBe('alice@example.test');
    expect($returned[0]['name'] ?? null)->toBe('Alice');
})->with('dblayer_drivers');

it('joins aggregate subqueries without changing outer join semantics', function (string $driver): void {
    $connection = 'performance_subquery_' . $driver;
    dblayerAddConnectionForDriver($driver, $connection);
    $schemaDriver = dblayerConnectionDriver($connection);
    $customers = dblayerTable('customers');
    $orders = dblayerTable('orders');

    DB::statement(
        sprintf(
            'create table %s (%s, name %s not null, status %s not null)',
            $customers,
            dblayerAutoIncrementPrimaryKey($schemaDriver),
            dblayerStringType($schemaDriver),
            dblayerStringType($schemaDriver, 20),
        ),
        [],
        $connection,
    );
    DB::statement(
        sprintf(
            'create table %s (%s, customer_id integer not null, order_date %s not null, total_amount integer not null)',
            $orders,
            dblayerAutoIncrementPrimaryKey($schemaDriver),
            dblayerStringType($schemaDriver, 10),
        ),
        [],
        $connection,
    );

    DB::table($customers, $connection)->insert([
        ['name' => 'Active With Orders', 'status' => 'active'],
        ['name' => 'Active Without Orders', 'status' => 'active'],
        ['name' => 'Inactive', 'status' => 'inactive'],
    ]);
    DB::table($orders, $connection)->insert([
        ['customer_id' => 1, 'order_date' => '2024-01-05', 'total_amount' => 40],
        ['customer_id' => 1, 'order_date' => '2024-01-20', 'total_amount' => 60],
        ['customer_id' => 3, 'order_date' => '2024-01-10', 'total_amount' => 90],
        ['customer_id' => 1, 'order_date' => '2024-02-01', 'total_amount' => 200],
    ]);

    $orderStats = DB::table($orders, $connection)
        ->select('customer_id')
        ->selectRaw('count(*) as total_orders')
        ->selectRaw('sum(total_amount) as total_spent')
        ->where('order_date', '>=', '2024-01-01')
        ->where('order_date', '<', '2024-02-01')
        ->groupBy('customer_id');

    $query = DB::table($customers, $connection)
        ->select($customers . '.id', $customers . '.name')
        ->selectRaw('coalesce(order_stats.total_orders, ?) as total_orders', [0])
        ->selectRaw('coalesce(order_stats.total_spent, 0) as total_spent')
        ->where($customers . '.status', '=', 'active')
        ->leftJoinSub(
            $orderStats,
            'order_stats',
            $customers . '.id',
            '=',
            'order_stats.customer_id',
        )
        ->orderBy($customers . '.id');

    expect($query->getBindings())->toBe([
        0,
        '2024-01-01',
        '2024-02-01',
        'active',
    ]);

    $rows = $query->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['name'])->toBe('Active With Orders')
        ->and(dblayerTestInt($rows[0]['total_orders']))->toBe(2)
        ->and(dblayerTestInt($rows[0]['total_spent']))->toBe(100)
        ->and($rows[1]['name'])->toBe('Active Without Orders')
        ->and(dblayerTestInt($rows[1]['total_orders']))->toBe(0)
        ->and(dblayerTestInt($rows[1]['total_spent']))->toBe(0);
})->with('dblayer_drivers');

it('returns a native execution plan for builder and facade queries', function (string $driver): void {
    $connection = 'performance_explain_' . $driver;
    dblayerAddConnectionForDriver($driver, $connection);
    $schemaDriver = dblayerConnectionDriver($connection);
    $table = dblayerTable('explain_items');

    DB::statement(
        sprintf(
            'create table %s (%s, lookup_value integer not null)',
            $table,
            dblayerAutoIncrementPrimaryKey($schemaDriver),
        ),
        [],
        $connection,
    );
    DB::table($table, $connection)->insert(['lookup_value' => 10]);

    $builder = DB::table($table, $connection)
        ->select('id')
        ->where('lookup_value', '=', 10);

    $builderPlan = $builder->explain();
    $facadePlan = DB::explain(
        $builder->toSql(),
        $builder->getBindings(),
        connection: $connection,
    );

    expect($builderPlan)->not->toBeEmpty()
        ->and($facadePlan)->not->toBeEmpty();

    expect(static fn(): array => DB::explain(
        sprintf('delete from %s', $table),
        connection: $connection,
    ))->toThrow(QueryException::class, 'Execution plans accept SELECT statements only');
    expect(DB::table($table, $connection)->count())->toBe(1);
})->with('dblayer_drivers');

it('aggregates enabled telemetry by parameterized query shape', function (string $driver): void {
    $connection = 'performance_shapes_' . $driver;
    dblayerAddConnectionForDriver($driver, $connection);
    $schemaDriver = dblayerConnectionDriver($connection);
    $table = dblayerTable('shape_items');

    DB::statement(
        sprintf(
            'create table %s (%s, name %s not null)',
            $table,
            dblayerAutoIncrementPrimaryKey($schemaDriver),
            dblayerStringType($schemaDriver),
        ),
        [],
        $connection,
    );
    DB::table($table, $connection)->insert([
        ['name' => 'one'],
        ['name' => 'two'],
    ]);

    DB::flushTelemetry();
    DB::enableTelemetry();

    DB::table($table, $connection)->where('id', '=', 1)->get();
    DB::table($table, $connection)->where('id', '=', 2)->get();
    DB::table($table, $connection)->where('name', '=', 'one')->get();

    $report = DB::queryShapeReport([50, 95], 0.0, null);
    $twoCallShape = null;

    foreach ($report['shapes'] as $shape) {
        if (($shape['calls'] ?? 0) === 2) {
            $twoCallShape = $shape;

            break;
        }
    }

    \PHPUnit\Framework\Assert::assertIsArray($twoCallShape);
    expect($report['query_count'])->toBe(3)
        ->and($report['shape_count'])->toBe(2)
        ->and($twoCallShape)->not->toBeNull()
        ->and($twoCallShape['success_count'])->toBe(2)
        ->and($twoCallShape['failure_count'])->toBe(0)
        ->and($twoCallShape['fingerprint'])->toMatch('/^[a-f0-9]{16}$/')
        ->and($twoCallShape['percentiles'])->toHaveKeys(['50', '95']);

    DB::flushTelemetry();
    Events::forgetAll();
    DB::enableTelemetry();
    DB::table($table, $connection)->where('id', '=', 1)->get();

    expect(DB::telemetry()['summary']['query_count'])->toBe(1);
})->with('dblayer_drivers');

it('resolves qualified derived projections without guessing computed aliases', function (string $driver): void {
    $name = 'qualified_projection';
    dblayerAddConnectionForDriver($driver, $name);
    $connection = DB::connection($name);
    $table = dblayerTable('qualified_rows');
    $connection->statement("create table {$table} (id integer primary key, tenant_id integer not null, amount integer not null)");
    $connection->table($table)->insert([
        ['id' => 1, 'tenant_id' => 1, 'amount' => 6],
        ['id' => 2, 'tenant_id' => 2, 'amount' => 8],
        ['id' => 3, 'tenant_id' => 1, 'amount' => 4],
        ['id' => 4, 'tenant_id' => 1, 'amount' => 8],
    ]);
    $source = $connection->table($table)->select('id', 'amount')->where('tenant_id', '=', 1);
    $query = $connection->query()->fromSub($source, 'selected')->where('selected.amount', '>=', 6)->orderBy('selected.id');
    $native = $connection->select("select id, amount from {$table} where tenant_id = ? and amount >= ? order by id", [1, 6]);

    expect($query->getBindings())->toBe([1, 6])
        ->and($query->get())->toBe($native)
        ->and(array_map(dblayerTestInt(...), $query->pluck('selected.id')))->toBe([1, 4])
        ->and(array_map(dblayerTestInt(...), $query->pluck('selected.amount', 'selected.id')))->toBe([1 => 6, 4 => 8])
        ->and($query->pluck('foreign.id'))->toBe([null, null])
        ->and($source->count())->toBe(3);

    $aliased = $query->cloneBuilder()->addSelectAs('selected.amount', 'id');
    expect($aliased->pluck('selected.id'))->toBe([null, null])
        ->and(array_map(dblayerTestInt(...), $aliased->pluck('id')))->toBe([6, 8]);
})->with('dblayer_drivers');

it('supports tenant-bound structured recursive CTEs without relaxing raw SQL validation', function (string $driver, bool $prefixed): void {
    $name = 'recursive_cte';
    $prefix = $prefixed ? 'cte_' : '';
    dblayerAddConnectionForDriver($driver, $name, ['prefix' => $prefix]);
    $connection = DB::connection($name);
    $table = dblayerTable('recursive_tree');
    $physicalTable = $prefix . $table;
    $connection->statement("create table {$physicalTable} (id integer primary key, tenant_id integer not null, parent_id integer null)");
    $connection->table($table)->insert([
        ['id' => 1, 'tenant_id' => 1, 'parent_id' => null],
        ['id' => 2, 'tenant_id' => 1, 'parent_id' => 1],
        ['id' => 3, 'tenant_id' => 1, 'parent_id' => 2],
        ['id' => 4, 'tenant_id' => 2, 'parent_id' => 1],
        ['id' => 5, 'tenant_id' => 1, 'parent_id' => 6],
        ['id' => 6, 'tenant_id' => 1, 'parent_id' => 5],
        ['id' => 7, 'tenant_id' => 1, 'parent_id' => 7],
    ]);

    $traverse = static function (int $tenant, int $root, int $depth) use ($connection, $table): array {
        $anchor = $connection->table($table)->select('id', 'tenant_id')->selectRaw('0 AS depth')
            ->where('id', '=', $root)->where('tenant_id', '=', $tenant);
        $recursive = $connection->table($table)->as('t')->select('t.id', 't.tenant_id')
            ->selectRaw('p.depth + 1 AS depth')
            ->joinComplexAs('descendants', 'p', static function (JoinClause $join): void {
                $join->on('t.parent_id', '=', 'p.id')->on('t.tenant_id', '=', 'p.tenant_id');
            })
            ->where('p.depth', '<', $depth);
        $query = $connection->query()->withRecursive('descendants', $anchor->unionAll($recursive))
            ->from('descendants')->select('id', 'depth')->orderBy('id')->orderBy('depth');

        expect($query->getBindings())->toBe([$root, $tenant, $depth]);

        return array_map(static fn(array $row): array => [dblayerTestInt($row['id']), dblayerTestInt($row['depth'])], $query->get());
    };

    expect($traverse(1, 1, 4))->toBe([[1, 0], [2, 1], [3, 2]])
        ->and($traverse(1, 1, 1))->toBe([[1, 0], [2, 1]])
        ->and($traverse(2, 1, 4))->toBe([])
        ->and($traverse(2, 4, 4))->toBe([[4, 0]])
        ->and($traverse(1, 1, 0))->toBe([[1, 0]])
        ->and($traverse(1, 5, 4))->toBe([[5, 0], [5, 2], [5, 4], [6, 1], [6, 3]])
        ->and($traverse(1, 7, 2))->toBe([[7, 0], [7, 1], [7, 2]])
        ->and($traverse(2, 5, 4))->toBe([]);

    expect(fn() => $connection->query()->withRecursive('unsafe', 'SELECT id FROM ' . $physicalTable . ' WHERE id = ? AND tenant_id = ? UNION ALL SELECT id FROM ' . $physicalTable, [1, 1]))
        ->toThrow(QueryException::class);

    if ($prefixed) {
        expect($connection->table('descendants')->select('descendants.id')->toSelectSql())
            ->toContain('cte_descendants');
    }
})->with('dblayer_drivers')->with([false, true]);

it('keeps bound predicate values and public component snapshots separate from executable SQL', function (string $driver): void {
    $connection = 'predicate_boundary_' . $driver;
    dblayerAddConnectionForDriver($driver, $connection);
    $schemaDriver = dblayerConnectionDriver($connection);
    $table = dblayerTable('predicate_boundary');
    DB::statement(sprintf('create table %s (%s, tenant_id integer not null, label %s, score integer not null)', $table, dblayerAutoIncrementPrimaryKey($schemaDriver), dblayerStringType($schemaDriver)), [], $connection);
    $value = "x' OR 1=1 --";
    DB::table($table, $connection)->insert([
        ['tenant_id' => 1, 'label' => $value, 'score' => 5],
        ['tenant_id' => 2, 'label' => $value, 'score' => 5],
        ['tenant_id' => 1, 'label' => 'different', 'score' => 5],
    ]);

    $query = DB::table($table, $connection)
        ->where('label', '=', $value)
        ->whereIn('tenant_id', [1, 2])
        ->whereBetween('score', [1, 10])
        ->whereNested(static function (QueryBuilder $nested): void {
            $nested->where('tenant_id', '=', 1)->whereRaw('score > ?', [0]);
        });
    $components = $query->getComponents();
    $payload = $query->toPayload();
    $bindings = [$value, 1, 2, 1, 10, 1, 0];

    expect($components['wheres'][0])->toBe(['type' => 'basic', 'column' => 'label', 'operator' => '=', 'value' => $value, 'boolean' => 'and'])
        ->and($payload->wheres[0])->toBe($components['wheres'][0])
        ->and($payload->wheres[1]['values'])->toBe([1, 2])
        ->and($payload->wheres[2]['values'])->toBe([1, 10])
        ->and($payload->bindings)->toBe($bindings)
        ->and($query->getBindings())->toBe($bindings)
        ->and($payload->containsRawFragments)->toBeTrue()
        ->and($query->toSql())->not->toContain($value)
        ->and($query->pluck('label'))->toBe([$value]);
})->with('dblayer_drivers');

it('captures child queries and join conditions with their bindings at attachment time', function (string $driver): void {
    $name = 'child_snapshot_' . $driver;
    dblayerAddConnectionForDriver($driver, $name);
    $connection = DB::connection($name);
    $table = dblayerTable('child_snapshot');
    $connection->statement("create table {$table} (id integer primary key)");
    $connection->table($table)->insert([['id' => 1], ['id' => 2], ['id' => 3]]);

    try {
        $child = $connection->table($table)->select('id')->where('id', 2);
        $existsChild = $nestedChild = $joinClause = null;
        $queries = [
            [$connection->query()->with('chosen_rows', $child)->from('chosen_rows'), [2], [2]],
            [$connection->query()->fromSub($child, 'chosen')->where('chosen.id', '>', 0), [2, 0], [2]],
            [$connection->table($table)->joinSub($child, 'chosen', "{$table}.id", '=', 'chosen.id')->select("{$table}.id"), [2], [2]],
            [$connection->table($table)->select('id')->where('id', 1)->unionAll($child), [1, 2], [1, 2]],
            [$connection->table($table)->whereExists(static function (QueryBuilder $query) use ($table, &$existsChild): void {
                $existsChild = $query->from($table)->where('id', 2);
            })->where('id', 1), [2, 1], [1]],
            [$connection->table($table)->whereNested(static function (QueryBuilder $query) use (&$nestedChild): void {
                $nestedChild = $query->where('id', 2);
            }), [2], [2]],
            [$connection->table($table)->joinComplexAs($table, 'chosen', static function (JoinClause $join) use ($table, &$joinClause): void {
                $joinClause = $join->on("{$table}.id", '=', 'chosen.id')->where('chosen.id', '=', 2);
            })->select("{$table}.id"), [2], [2]],
            [$connection->table($table)->where('id', '=', $child), [2], [2]],
            [$connection->table($table)->whereIn('id', $child), [2], [2]],
            [$connection->table($table)->whereNotIn('id', $child), [2], [1, 3]],
        ];

        $child->whereRaw('id <> ?', [2]);
        $existsChild?->where('id', 3);
        $nestedChild?->where('id', 3);
        $joinClause?->where('chosen.id', '=', 3);

        foreach ($queries as [$query, $bindings, $expected]) {
            $ids = array_map(dblayerTestInt(...), array_column($query->get(), 'id'));
            sort($ids);
            expect($query->getBindings())->toBe($bindings)
                ->and($query->toPayload()->containsRawFragments)->toBeFalse()
                ->and($ids)->toBe($expected);
        }
    } finally {
        $connection->statement("drop table {$table}");
    }
})->with('dblayer_drivers');

it('replaces projection and source bindings without changing the original cloned query', function (string $driver): void {
    $connection = 'replacement_bindings_' . $driver;
    dblayerAddConnectionForDriver($driver, $connection);
    $schemaDriver = dblayerConnectionDriver($connection);
    $table = dblayerTable('replacement_bindings');
    DB::statement(sprintf('create table %s (%s, score integer not null)', $table, dblayerAutoIncrementPrimaryKey($schemaDriver)), [], $connection);
    DB::table($table, $connection)->insert([['score' => 10], ['score' => 20]]);

    $source = DB::table($table, $connection)->select('score')->where('score', '>=', 10);
    $original = DB::table($table, $connection)->fromSub($source, 'derived')
        ->selectRaw('score + ? AS score', [100])
        ->where('score', '=', 20);
    $replacement = $original->cloneBuilder()->select('score')->from($table);

    expect($original->getBindings())->toBe([100, 10, 20])
        ->and($replacement->getBindings())->toBe([20])
        ->and($replacement->get())->toHaveCount(1);

    $newSource = DB::table($table, $connection)->select('score')->where('score', '>=', 20);
    $replacement->fromSub($source, 'derived')->fromSub($newSource, 'derived');
    expect($replacement->getBindings())->toBe([20, 20])
        ->and($replacement->get())->toHaveCount(1);

    $replacement->fromSub('select score from ' . $table . ' where score >= ?', 'derived', [15]);
    expect($replacement->getBindings())->toBe([15, 20])
        ->and($replacement->get())->toHaveCount(1)
        ->and($original->getBindings())->toBe([100, 10, 20]);
})->with('dblayer_drivers');
