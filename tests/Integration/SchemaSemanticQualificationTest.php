<?php

declare(strict_types=1);

use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\CheckPredicate;
use Infocyph\DBLayer\Schema\SchemaManager;

it('captures deterministic native table descriptors on a single writer', function (string $driver): void {
    $prefix = dblayerTable('snapshot') . '_';
    dblayerAddConnectionForDriver($driver, 'native_snapshot', ['prefix' => $prefix]);
    $connection = DB::connection('native_snapshot');
    $schema = new SchemaManager($connection);
    $parent = 'parent_rows';
    $child = 'child_rows';
    $schema->create($parent, static fn(Blueprint $table) => $table->integer('id')->primary());

    try {
        $schema->create($child, static function (Blueprint $table) use ($parent): void {
            $table->integer('id')->primary();
            $table->integer('parent_id');
            $table->index('parent_id', 'snapshot_parent_idx');
            $table->foreign('parent_id', 'snapshot_parent_fk')->references('id')->on($parent);
            $table->check('snapshot_positive_id', CheckPredicate::compare('id', '>', 0));
        });

        $connection->setFetchMode(PDO::FETCH_NUM);
        $snapshot = $schema->snapshot([$parent, $child]);
        $namespace = $schema->inspectColumns($child)[0]['namespace'];
        $captured = $snapshot['tables'][$namespace . '.' . $prefix . $child];
        expect($snapshot['driver'])->toBe($driver)
            ->and(array_keys($snapshot['tables']))->toBe([$namespace . '.' . $prefix . $child, $namespace . '.' . $prefix . $parent])
            ->and(json_encode($snapshot, JSON_THROW_ON_ERROR))->toBe(json_encode($schema->snapshot([$child, $parent]), JSON_THROW_ON_ERROR))
            ->and(array_column($captured['columns'], 'name'))->toBe(['id', 'parent_id'])
            ->and($captured['primaryKey']['columns'])->toBe(['id'])
            ->and(array_column($captured['indexes'], 'index'))->toContain('snapshot_parent_idx')
            ->and(array_column($captured['foreignKeys'], 'referencedTable'))->toBe([$prefix . $parent])
            ->and(array_column($captured['checks'], 'name'))->toBe(['snapshot_positive_id'])
            ->and($connection->getFetchMode())->toBe(PDO::FETCH_NUM);
    } finally {
        $schema->dropIfExists($child);
        $schema->dropIfExists($parent);
    }
})->with('dblayer_drivers');

it('enumerates physical SQLite main tables without following a temporary name shadow', function (): void {
    dblayerAddConnectionForDriver('sqlite', 'main_snapshot', ['prefix' => 'physical_']);
    $connection = DB::connection('main_snapshot');
    $schema = new SchemaManager($connection);
    $schema->create('items', static fn(Blueprint $table) => $table->integer('id')->primary());
    $connection->getPdo()->exec('CREATE TEMP TABLE physical_items (shadow integer)');

    $snapshot = $schema->snapshot();
    expect(array_keys($snapshot['tables']))->toBe(['main.physical_items'])
        ->and(array_column($snapshot['tables']['main.physical_items']['columns'], 'name'))->toBe(['id'])
        ->and($schema->inspectColumns('items')[0]['name'])->toBe('shadow');
});

it('qualifies native key and CHECK ownership through logical prefixes and exact physical names', function (string $driver): void {
    $prefix = dblayerTable('sem') . '_';
    dblayerAddConnectionForDriver($driver, 'semantic_owner', ['prefix' => $prefix]);
    $schema = new SchemaManager(DB::connection('semantic_owner'));
    $name = dblayerTable('owner');
    $index = dblayerTable('sem_idx');
    $check = dblayerTable('sem_check');
    $definition = static function (Blueprint $table) use ($index, $check): void {
        $table->integer('id')->primary();
        $table->integer('quantity');
        $table->index('quantity', $index);
        $table->check($check, CheckPredicate::compare('quantity', '>', 0));
    };
    $equivalent = ['status' => 'equivalent', 'differences' => []];
    $qualified = null;
    $shadow = null;

    try {
        $schema->create($name, $definition);
        $column = $schema->inspectColumns($name)[0];
        expect($column['table'])->toBe($prefix . $name);
        $qualified = $column['namespace'] . '.' . $column['table'];
        $shadow = $column['namespace'] . '.' . $name;
        $schema->create($shadow, static function (Blueprint $table): void {
            $table->integer('id');
            $table->integer('quantity');
        });

        foreach ([$name, $qualified] as $target) {
            expect($schema->comparePrimaryKeySemantics($target, ['id']))->toBe($equivalent)
                ->and($schema->compareIndexSemantics($target, $index, ['quantity']))->toBe($equivalent)
                ->and($schema->compareCheckSemantics($target, $definition))->toBe($equivalent);
        }
        expect($schema->comparePrimaryKeySemantics($shadow, ['id'])['status'])->toBe('mismatch')
            ->and($schema->compareIndexSemantics($shadow, $index, ['quantity'])['status'])->toBe('mismatch')
            ->and($schema->compareCheckSemantics($shadow, $definition)['status'])->toBe('mismatch');
    } finally {
        if ($shadow !== null) {
            $schema->dropIfExists($shadow);
        }
        $schema->dropIfExists($qualified ?? $name);
    }
})->with('dblayer_drivers');

it('isolates same-name native CHECKs and indexes in different network schemas', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'semantic_namespace');
    $connection = DB::connection('semantic_namespace');
    $schema = new SchemaManager($connection);
    $writer = $connection->getPdo();
    $left = dblayerTable('sem_left');
    $right = dblayerTable('sem_right');
    $name = dblayerTable('same_name');
    $index = dblayerTable('same_idx');
    $check = dblayerTable('same_check');
    $definition = static function (Blueprint $table) use ($index, $check): void {
        $table->integer('quantity');
        $table->integer('minimum');
        $table->index('quantity', $index);
        $table->check($check, CheckPredicate::compare('quantity', '>', 0));
    };

    $writer->exec('CREATE SCHEMA ' . $left);
    try {
        $writer->exec('CREATE SCHEMA ' . $right);
        try {
            $schema->create($left . '.' . $name, $definition);
            $schema->create($right . '.' . $name, static function (Blueprint $table) use ($index, $check): void {
                $table->integer('quantity');
                $table->integer('minimum');
                $table->index('minimum', $index);
                $table->check($check, CheckPredicate::compare('quantity', '>=', 0));
            });
            expect($schema->compareCheckSemantics($left . '.' . $name, $definition)['status'])->toBe('equivalent')
                ->and($schema->compareCheckSemantics($right . '.' . $name, $definition)['status'])->toBe('mismatch')
                ->and($schema->compareIndexSemantics($left . '.' . $name, $index, ['quantity'])['status'])->toBe('equivalent')
                ->and($schema->compareIndexSemantics($right . '.' . $name, $index, ['quantity'])['status'])->toBe('mismatch');
        } finally {
            $schema->dropIfExists($right . '.' . $name);
            $writer->exec('DROP SCHEMA ' . $right);
        }
    } finally {
        $schema->dropIfExists($left . '.' . $name);
        $writer->exec('DROP SCHEMA ' . $left);
    }
})->with(['pgsql', 'mssql']);

it('rejects MySQL-family temporary shadows and nonexact catalog spellings', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'semantic_shadow');
    $connection = DB::connection('semantic_shadow');
    $schema = new SchemaManager($connection);
    $writer = $connection->getPdo();
    $name = dblayerTable('sem_shadow');
    $check = dblayerTable('sem_check');
    $definition = static function (Blueprint $table) use ($check): void {
        $table->integer('quantity');
        $table->check($check, CheckPredicate::compare('quantity', '>', 0));
    };

    try {
        $schema->create($name, $definition);
        expect($schema->compareCheckSemantics($name, $definition)['status'])->toBe('equivalent')
            ->and($schema->compareCheckSemantics(strtoupper($name), $definition)['status'])->toBe('unsupported');
        $writer->exec("CREATE TEMPORARY TABLE $name (quantity INTEGER)");
        try {
            expect($schema->compareCheckSemantics($name, $definition)['status'])->toBe('unsupported')
                ->and(fn(): array => $schema->inspectIndexSemantics($name))->toThrow(SchemaException::class);
        } finally {
            $writer->exec("DROP TEMPORARY TABLE $name");
        }
        expect($schema->compareCheckSemantics($name, $definition)['status'])->toBe('equivalent');
    } finally {
        $schema->dropIfExists($name);
    }
})->with(['mysql', 'mariadb']);

it('rejects hidden SQL Server CHECK definitions even for an empty expectation', function (): void {
    dblayerAddConnectionForDriver('mssql', 'semantic_permissions');
    $connection = DB::connection('semantic_permissions');
    $schema = new SchemaManager($connection);
    $writer = $connection->getPdo();
    $name = dblayerTable('sem_hidden');
    $user = dblayerTable('sem_reader');
    $check = dblayerTable('sem_check');
    $definition = static function (Blueprint $table) use ($check): void {
        $table->integer('quantity');
        $table->check($check, CheckPredicate::compare('quantity', '>', 0));
    };
    $empty = static function (Blueprint $table): void {
        $table->integer('quantity');
    };

    $qualified = 'dbo.' . $name;
    try {
        $schema->create($qualified, $definition);
        $writer->exec("CREATE USER $user WITHOUT LOGIN");
        try {
            $writer->exec("GRANT SELECT ON OBJECT::$qualified TO $user");
            $writer->exec("DENY VIEW DEFINITION ON OBJECT::$qualified TO $user");
            $writer->exec("EXECUTE AS USER = '$user'");
            try {
                expect($schema->compareCheckSemantics($qualified, $empty)['status'])->toBe('unsupported')
                    ->and($schema->compareCheckSemantics($qualified, $definition)['status'])->toBe('unsupported')
                    ->and(fn(): array => $schema->inspectIndexSemantics($qualified))->toThrow(SchemaException::class);
            } finally {
                $writer->exec('REVERT');
            }
            $writer->exec("REVOKE VIEW DEFINITION ON OBJECT::$qualified FROM $user");
            $writer->exec("GRANT VIEW DEFINITION ON OBJECT::$qualified TO $user");
            $writer->exec("EXECUTE AS USER = '$user'");
            try {
                expect($schema->compareCheckSemantics($qualified, $definition)['status'])->toBe('equivalent')
                    ->and($schema->compareCheckSemantics($qualified, $empty)['status'])->toBe('mismatch');
            } finally {
                $writer->exec('REVERT');
            }
        } finally {
            $writer->exec('DROP USER ' . $user);
        }
    } finally {
        $schema->dropIfExists($qualified);
    }
});

it('refuses to certify a different native CHECK function or an invisible table', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'semantic_unsupported');
    $connection = DB::connection('semantic_unsupported');
    $schema = new SchemaManager($connection);
    $writer = $connection->getPdo();
    $name = dblayerTable('sem_unknown');
    $check = dblayerTable('sem_check');
    $definition = static function (Blueprint $table) use ($check): void {
        $table->integer('quantity');
        $table->check($check, CheckPredicate::compare('quantity', '>', 0));
    };

    try {
        $writer->exec("CREATE TABLE $name (quantity INTEGER, CONSTRAINT $check CHECK (ABS(quantity) > 0))");
        $result = $schema->compareCheckSemantics($name, $definition);
        expect($result['status'])->toBe($driver === 'sqlite' ? 'mismatch' : 'unsupported')
            ->and($schema->compareCheckSemantics(dblayerTable('sem_absent'), $definition)['status'])->toBe('unsupported');
    } finally {
        $schema->dropIfExists($name);
    }
})->with('dblayer_drivers');
