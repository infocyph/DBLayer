<?php

declare(strict_types=1);

use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\CheckPredicate;
use Infocyph\DBLayer\Schema\SchemaManager;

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
    $empty = static fn(Blueprint $table) => $table->integer('quantity');

    try {
        $schema->create($name, $definition);
        $column = $schema->inspectColumns($name)[0];
        $qualified = $column['namespace'] . '.' . $name;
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
        $schema->dropIfExists($name);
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
