<?php

declare(strict_types=1);

use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Query\Expression;
use Infocyph\DBLayer\Schema\Blueprint;
use Infocyph\DBLayer\Schema\CheckPredicate;
use Infocyph\DBLayer\Schema\ColumnDefinition;
use Infocyph\DBLayer\Schema\SchemaColumnCompiler;
use Infocyph\DBLayer\Schema\SchemaGrammar;

it('compiles every supported column type for each dialect', function (
    string $driver,
    array $expected,
): void {
    $table = new Blueprint('type_matrix', true);
    $table->bigInteger('big_value')->unsigned();
    $table->binary('binary_value');
    $table->boolean('bool_value')->default(true);
    $table->date('date_value');
    $table->dateTime('datetime_value');
    $table->decimal('decimal_value', 12, 4);
    $table->float('float_value');
    $table->integer('integer_value');
    $table->json('json_value');
    $table->smallInteger('small_value');
    $table->string('string_value', 120);
    $table->text('text_value')->nullable();
    $table->timestamp('timestamp_value')->useCurrent();
    $table->uuid('uuid_value');

    $sql = implode(' ', (new SchemaGrammar($driver))->compile($table));

    foreach ($expected as $fragment) {
        expect($sql)->toContain($fragment);
    }
})->with([
    'mysql' => ['mysql', [
        '`big_value` BIGINT UNSIGNED',
        '`binary_value` BLOB',
        '`bool_value` TINYINT(1)',
        '`datetime_value` DATETIME',
        '`decimal_value` DECIMAL(12, 4)',
        '`float_value` FLOAT',
        '`json_value` JSON',
        '`string_value` VARCHAR(120)',
        '`uuid_value` CHAR(36)',
    ]],
    'pgsql' => ['pgsql', [
        '"big_value" BIGINT',
        '"binary_value" BYTEA',
        '"bool_value" BOOLEAN',
        '"decimal_value" DECIMAL(12, 4)',
        '"float_value" FLOAT',
        '"json_value" JSON',
        '"string_value" VARCHAR(120)',
        '"uuid_value" UUID',
    ]],
    'sqlite' => ['sqlite', [
        '"big_value" INTEGER',
        '"binary_value" BLOB',
        '"bool_value" BOOLEAN',
        '"datetime_value" TEXT',
        '"decimal_value" DECIMAL(12, 4)',
        '"float_value" REAL',
        '"json_value" TEXT',
        '"string_value" TEXT',
        '"uuid_value" TEXT',
    ]],
]);

it('compiles column modifiers composite indexes and foreign-key actions', function (
    string $driver,
): void {
    $table = new Blueprint('children', true);
    $table->bigIncrements();
    $table->bigInteger('tenant_id')->unsigned();
    $table->bigInteger('parent_id')->unsigned();
    $table->string('code')->default("child's code");
    $table->unique(['tenant_id', 'code'], 'children_tenant_code_unique');
    $table->index(['tenant_id', 'parent_id'], 'children_parent_lookup');
    $table->foreign(['tenant_id', 'parent_id'], 'children_parent_foreign')
        ->references(['tenant_id', 'id'])
        ->on('parents')
        ->onDelete('cascade')
        ->onUpdate('restrict');

    $sql = implode(' ', (new SchemaGrammar($driver))->compile($table));

    expect($sql)->toContain('children_tenant_code_unique')
        ->toContain('children_parent_lookup')
        ->toContain('children_parent_foreign')
        ->toContain('ON DELETE CASCADE')
        ->toContain('ON UPDATE RESTRICT')
        ->toContain("child''s code");
})->with(['mysql', 'pgsql', 'sqlite']);

it('compiles driver-specific alter and drop operations', function (
    string $driver,
    array $expected,
): void {
    $table = new Blueprint('accounts');
    $table->dropColumn('obsolete');
    $table->renameColumn('old_name', 'new_name');
    $table->dropIndex('accounts_email_index');

    $table->dropForeign('accounts_tenant_foreign');

    $sql = implode(' ', (new SchemaGrammar($driver))->compile($table));

    foreach ($expected as $fragment) {
        expect($sql)->toContain($fragment);
    }
})->with([
    'mysql' => ['mysql', [
        'DROP COLUMN `obsolete`',
        'RENAME COLUMN `old_name` TO `new_name`',
        'DROP INDEX `accounts_email_index` ON `accounts`',
        'DROP FOREIGN KEY `accounts_tenant_foreign`',
    ]],
    'pgsql' => ['pgsql', [
        'DROP COLUMN "obsolete"',
        'RENAME COLUMN "old_name" TO "new_name"',
        'DROP INDEX "accounts_email_index"',
        'DROP CONSTRAINT "accounts_tenant_foreign"',
    ]],
    'sqlite' => ['sqlite', [
        'DROP COLUMN "obsolete"',
        'RENAME COLUMN "old_name" TO "new_name"',
        'DROP INDEX "accounts_email_index"',
        'DROP CONSTRAINT "accounts_tenant_foreign"',
    ]],
]);

it('keeps PostgreSQL index and table operations in the declared schema', function (): void {
    $grammar = new SchemaGrammar('pgsql');
    $table = new Blueprint('tenant.items');
    $table->dropIndex('items_code_index');
    $table->renameIndex('items_old_index', 'items_new_index');

    expect($grammar->compile($table))->toBe([
        'DROP INDEX "tenant"."items_code_index"',
        'ALTER INDEX "tenant"."items_old_index" RENAME TO "items_new_index"',
    ])->and($grammar->compileRename('tenant.items', 'tenant.renamed'))
        ->toBe('ALTER TABLE "tenant"."items" RENAME TO "renamed"');

    expect(fn(): string => $grammar->compileRename('tenant.items', 'other.renamed'))
        ->toThrow(SchemaException::class);

    $other = new Blueprint('tenant.items');
    $other->dropIndex('other.items_code_index');
    expect(fn(): array => $grammar->compile($other))->toThrow(SchemaException::class);
});

it('qualifies SQLite index names instead of indexed table names', function (): void {
    $grammar = new SchemaGrammar('sqlite');
    $table = new Blueprint('aux.items', true);
    $table->integer('id')->index();
    $table->unique('id', 'explicit_unique');

    expect($grammar->compile($table))->toBe([
        'CREATE TABLE "aux"."items" ("id" INTEGER NOT NULL)',
        'CREATE UNIQUE INDEX "aux"."explicit_unique" ON "items" ("id")',
        'CREATE INDEX "aux"."aux_items_id_index" ON "items" ("id")',
    ]);

    $alter = new Blueprint('aux.items');
    $alter->dropIndex('aux_items_id_index');
    expect($grammar->compile($alter))->toBe(['DROP INDEX "aux"."aux_items_id_index"'])
        ->and($grammar->compileRename('aux.items', 'aux.renamed'))
        ->toBe('ALTER TABLE "aux"."items" RENAME TO "renamed"');

    $invalid = new Blueprint('aux.items');
    $invalid->dropIndex('main.items_id_index');
    expect(fn(): array => $grammar->compile($invalid))->toThrow(SchemaException::class)
        ->and(fn(): string => $grammar->compileRename('aux.items', 'main.renamed'))->toThrow(SchemaException::class);
});

it('validates SQL Server rename identifiers before emitting sp_rename', function (): void {
    $grammar = new SchemaGrammar('mssql');
    $overlong = str_repeat('a', 129);
    $column = new Blueprint('dbo.items');
    $column->renameColumn('old_name', $overlong);
    $index = new Blueprint('dbo.items');
    $index->renameIndex($overlong, 'new_index');

    expect(fn(): array => $grammar->compile($column))->toThrow(SchemaException::class)
        ->and(fn(): array => $grammar->compile($index))->toThrow(SchemaException::class)
        ->and(fn(): string => $grammar->compileRename('dbo.items', 'dbo.' . $overlong))->toThrow(SchemaException::class)
        ->and($grammar->compileRename('dbo.items', 'renamed'))->toBe("EXEC sp_rename N'dbo.items', N'renamed'");
});

it('uses the PostgreSQL table leaf for conventional implicit primary names', function (): void {
    $grammar = new SchemaGrammar('pgsql');
    $table = new Blueprint('tenant.items');
    $table->dropPrimary();
    expect($grammar->compile($table))->toBe(['ALTER TABLE "tenant"."items" DROP CONSTRAINT "items_pkey"']);

    $long = new Blueprint(str_repeat('a', 60));
    $long->dropPrimary();
    expect(fn(): array => $grammar->compile($long))->toThrow(SchemaException::class);

    $explicit = new Blueprint(str_repeat('a', 60));
    $explicit->dropPrimary('actual_key');
    expect($grammar->compile($explicit)[0])->toContain('DROP CONSTRAINT "actual_key"');
});

it('compiles named scalar, column and null CHECK predicates for create', function (string $driver): void {
    $table = new Blueprint('items', true);
    $table->integer('quantity');
    $table->integer('minimum');
    $table->string('label')->nullable();
    $table->boolean('active');
    $table->check('quantity_positive', CheckPredicate::compare('quantity', '>=', 0));
    $table->check('quantity_minimum', CheckPredicate::compareColumns('quantity', '>=', 'minimum'));
    $table->check('label_present', CheckPredicate::isNull('label', true));
    $table->check('label_allowed', CheckPredicate::compare('label', '<>', "it's invalid"));
    $table->check('active_only', CheckPredicate::compare('active', '=', true));

    $sql = (new SchemaGrammar($driver))->compile($table)[0];
    expect($sql)->toContain('quantity_positive')->toContain('quantity_minimum')
        ->toContain('label_present')->toContain('IS NOT NULL')
        ->toContain("it''s invalid")->toContain('active_only');
})->with(['mysql', 'mariadb', 'pgsql', 'sqlite', 'mssql']);

it('compiles CHECK membership with native scalar literals', function (string $driver): void {
    $table = new Blueprint('items', true);
    $table->string('state');
    $table->integer('quantity');
    $table->check('state_valid', CheckPredicate::in('state', ['ready', "it's pending"]));
    $table->check('quantity_valid', CheckPredicate::in('quantity', [0, 1, 2], true));

    $sql = (new SchemaGrammar($driver))->compile($table)[0];
    expect($sql)->toContain('IN (')->toContain("it''s pending")->toContain('NOT IN (0, 1, 2)');
})->with(['mysql', 'mariadb', 'pgsql', 'sqlite', 'mssql']);

it('rejects unsafe or empty CHECK membership', function (): void {
    expect(fn() => CheckPredicate::in('state', []))->toThrow(SchemaException::class)
        ->and(fn() => CheckPredicate::in('quantity', [INF]))->toThrow(SchemaException::class)
        ->and(fn() => CheckPredicate::in('state', ['bad' . chr(0)]))->toThrow(SchemaException::class)
        ->and(fn() => CheckPredicate::in('state', ['bad' . chr(92)]))->toThrow(SchemaException::class);
});

it('compiles nested CHECK logic with explicit grouping', function (string $driver): void {
    $table = new Blueprint('items', true);
    $table->integer('quantity');
    $table->integer('minimum');
    $table->string('state')->nullable();
    $table->check('valid_item', CheckPredicate::allOf(
        CheckPredicate::compareColumns('quantity', '>=', 'minimum'),
        CheckPredicate::anyOf(
            CheckPredicate::isNull('state'),
            CheckPredicate::negate(CheckPredicate::in('state', ['blocked', 'closed'])),
        ),
    ));

    $sql = (new SchemaGrammar($driver))->compile($table)[0];
    expect($sql)->toContain(') AND (')->toContain(') OR (NOT (')->toContain($driver === 'mssql' ? "IN (N'blocked', N'closed')" : "IN ('blocked', 'closed')");
})->with(['mysql', 'mariadb', 'pgsql', 'sqlite', 'mssql']);

it('validates columns inside nested CHECK logic', function (): void {
    $table = new Blueprint('items', true);
    $table->integer('quantity');
    $table->check('valid_item', CheckPredicate::anyOf(
        CheckPredicate::compare('quantity', '>=', 0),
        CheckPredicate::negate(CheckPredicate::isNull('missing')),
    ));
    expect(fn(): array => (new SchemaGrammar('pgsql'))->compile($table))->toThrow(SchemaException::class, 'Unknown CHECK column');
});

it('rejects invalid structured CHECK definitions before DDL', function (): void {
    $predicate = CheckPredicate::compare('quantity', '>=', 0);
    $table = new Blueprint('items', true);
    $table->integer('other');
    $table->check('positive', $predicate);
    expect(fn(): array => (new SchemaGrammar('pgsql'))->compile($table))->toThrow(SchemaException::class)
        ->and(fn() => $table->check('positive', $predicate))->toThrow(SchemaException::class)
        ->and(fn() => CheckPredicate::compare('quantity', 'OR 1=1', 0))->toThrow(SchemaException::class)
        ->and(fn() => CheckPredicate::compare('quantity', '=', INF))->toThrow(SchemaException::class);

    $alter = new Blueprint('items');
    $alter->check('positive', $predicate);
    expect((new SchemaGrammar('sqlite'))->compile($alter))->toBe(['ALTER TABLE "items" ADD CONSTRAINT "positive" CHECK ("quantity" >= 0)']);
});

it('compiles native named CHECK addition and removal', function (string $driver, string $add, string $drop): void {
    $table = new Blueprint('items');
    $table->check('positive', CheckPredicate::compare('quantity', '>=', 0));
    $table->dropCheck('previous_check');

    expect((new SchemaGrammar($driver))->compile($table))->toBe([$add, $drop]);
})->with([
    'mysql' => ['mysql', 'ALTER TABLE `items` ADD CONSTRAINT `positive` CHECK (`quantity` >= 0)', 'ALTER TABLE `items` DROP CHECK `previous_check`'],
    'mariadb' => ['mariadb', 'ALTER TABLE `items` ADD CONSTRAINT `positive` CHECK (`quantity` >= 0)', 'ALTER TABLE `items` DROP CONSTRAINT `previous_check`'],
    'pgsql' => ['pgsql', 'ALTER TABLE "items" ADD CONSTRAINT "positive" CHECK ("quantity" >= 0)', 'ALTER TABLE "items" DROP CONSTRAINT "previous_check"'],
    'sqlite' => ['sqlite', 'ALTER TABLE "items" ADD CONSTRAINT "positive" CHECK ("quantity" >= 0)', 'ALTER TABLE "items" DROP CONSTRAINT "previous_check"'],
    'mssql' => ['mssql', 'ALTER TABLE [items] WITH CHECK ADD CONSTRAINT [positive] CHECK ([quantity] >= 0)', 'ALTER TABLE [items] DROP CONSTRAINT [previous_check]'],
]);

it('rejects create-time CHECK drops', function (): void {
    expect(fn() => (new Blueprint('items', true))->dropCheck('positive'))->toThrow(SchemaException::class);
});

it('compiles native nullability alteration without redefining the column', function (string $driver): void {
    $table = new Blueprint('tenant.items');
    $table->setNotNull('quantity');
    $table->dropNotNull('label');
    expect((new SchemaGrammar($driver))->compile($table))->toBe([
        'ALTER TABLE "tenant"."items" ALTER COLUMN "quantity" SET NOT NULL',
        'ALTER TABLE "tenant"."items" ALTER COLUMN "label" DROP NOT NULL',
    ]);
})->with(['pgsql', 'sqlite']);

it('rejects standalone nullability alteration where a full column definition is required', function (string $driver): void {
    $table = new Blueprint('items');
    $table->setNotNull('quantity');
    expect(fn(): array => (new SchemaGrammar($driver))->compile($table))->toThrow(SchemaException::class);
})->with(['mysql', 'mariadb', 'mssql']);

it('rejects invalid nullability alteration declarations', function (): void {
    expect(fn() => (new Blueprint('items', true))->setNotNull('quantity'))->toThrow(SchemaException::class)
        ->and(fn() => (new Blueprint('items'))->dropNotNull('items.quantity'))->toThrow(SchemaException::class);
});

it('compiles explicit native column collations without altering defaults', function (string $driver, string $collation, string $expected): void {
    $table = new Blueprint('items', true);
    $table->string('label', 40)->collation($collation);
    $table->string('ordinary', 40);
    $sql = (new SchemaGrammar($driver))->compile($table)[0];
    expect($sql)->toContain($expected)->and(substr_count($sql, ' COLLATE '))->toBe(1);
})->with([
    ['mysql', 'utf8mb4_bin', 'COLLATE utf8mb4_bin'],
    ['mariadb', 'utf8mb4_bin', 'COLLATE utf8mb4_bin'],
    ['pgsql', 'pg_catalog.C', 'COLLATE "pg_catalog"."C"'],
    ['sqlite', 'BINARY', 'COLLATE "BINARY"'],
    ['mssql', 'Latin1_General_100_BIN2', 'COLLATE Latin1_General_100_BIN2'],
]);

it('rejects invalid explicit collation definitions', function (): void {
    $table = new Blueprint('items', true);
    $table->integer('quantity')->collation('BINARY');
    expect(fn(): array => (new SchemaGrammar('sqlite'))->compile($table))->toThrow(SchemaException::class);
    expect(fn() => (new Blueprint('items'))->string('label')->collation('x; DROP TABLE items'))->toThrow(SchemaException::class);
    $qualified = new Blueprint('items', true);
    $qualified->string('label')->collation('schema.BINARY');
    expect(fn(): array => (new SchemaGrammar('sqlite'))->compile($qualified))->toThrow(SchemaException::class);
});

it('retains native collation in supported full column changes', function (string $driver, string $collation, string $expected): void {
    $table = new Blueprint('items');
    $table->string('label', 40)->collation($collation)->change();
    expect((new SchemaGrammar($driver))->compile($table)[0])->toContain($expected);
})->with([
    ['mysql', 'utf8mb4_bin', 'COLLATE utf8mb4_bin'],
    ['mariadb', 'utf8mb4_bin', 'COLLATE utf8mb4_bin'],
    ['pgsql', 'C', 'COLLATE "C"'],
    ['mssql', 'Latin1_General_100_BIN2', 'COLLATE Latin1_General_100_BIN2'],
]);

it('compiles bounded binary storage without changing unbounded binary', function (string $driver, string $bounded, string $unbounded): void {
    $table = new Blueprint('items', true);
    $table->binary('key_bytes', 32)->nullable();
    $table->binary('payload');
    $sql = (new SchemaGrammar($driver))->compile($table)[0];
    expect($sql)->toContain($bounded)->toContain($unbounded);
})->with([
    ['mysql', '`key_bytes` VARBINARY(32)', '`payload` BLOB'],
    ['mariadb', '`key_bytes` VARBINARY(32)', '`payload` BLOB'],
    ['pgsql', '"key_bytes" BYTEA CHECK (octet_length("key_bytes") <= 32)', '"payload" BYTEA'],
    ['sqlite', '"key_bytes" BLOB CHECK ("key_bytes" IS NULL OR (typeof("key_bytes") = \'blob\' AND length("key_bytes") <= 32))', '"payload" BLOB'],
    ['mssql', '[key_bytes] VARBINARY(32)', '[payload] VARBINARY(MAX)'],
]);

it('rejects invalid binary lengths and unsupported bounded binary changes', function (): void {
    expect(fn() => (new Blueprint('items'))->binary('key_bytes', 0))->toThrow(SchemaException::class)
        ->and(fn() => (new Blueprint('items'))->binary('key_bytes', 8001))->toThrow(SchemaException::class);
    $alter = new Blueprint('items');
    $alter->binary('key_bytes', 32)->change();
    expect(fn(): array => (new SchemaGrammar('pgsql'))->compile($alter))->toThrow(SchemaException::class)
        ->and(fn(): array => (new SchemaGrammar('sqlite'))->compile($alter))->toThrow(SchemaException::class);
});

it('compiles a structured byte length discriminator for binary keys', function (string $driver, string $expected): void {
    $table = new Blueprint('items', true);
    $table->binary('key_bytes', 16);
    $table->integer('key_length');
    $table->check('key_length_valid', CheckPredicate::byteLengthEquals('key_bytes', 'key_length'));
    expect((new SchemaGrammar($driver))->compile($table)[0])->toContain($expected);
})->with([
    ['mysql', 'octet_length(`key_bytes`) = `key_length`'],
    ['mariadb', 'octet_length(`key_bytes`) = `key_length`'],
    ['pgsql', 'octet_length("key_bytes") = "key_length"'],
    ['sqlite', 'length("key_bytes") = "key_length"'],
    ['mssql', 'DATALENGTH([key_bytes]) = [key_length]'],
]);

it('reports transactional ddl support explicitly', function (): void {
    expect((new SchemaGrammar('mysql'))->supportsTransactionalDdl())->toBeFalse()
        ->and((new SchemaGrammar('pgsql'))->supportsTransactionalDdl())->toBeTrue()
        ->and((new SchemaGrammar('sqlite'))->supportsTransactionalDdl())->toBeTrue();
});

it('compiles every supported scalar default for each dialect', function (
    string $driver,
    string $boolean,
): void {
    $table = new Blueprint('default_matrix', true);
    $table->string('nullable_value')->nullable()->default(null);
    $table->boolean('bool_value')->default(false);
    $table->integer('integer_value')->default(-42);
    $table->float('float_value')->default(12.5);
    $table->string('string_value')->default("it's safe");

    $sql = (new SchemaGrammar($driver))->compile($table)[0];

    expect($sql)->toContain('DEFAULT NULL')
        ->toContain('DEFAULT ' . $boolean)
        ->toContain('DEFAULT -42')
        ->toContain('DEFAULT 12.5')
        ->toContain("DEFAULT 'it''s safe'");
})->with([
    'mysql' => ['mysql', '0'],
    'pgsql' => ['pgsql', 'FALSE'],
    'sqlite' => ['sqlite', '0'],
]);

it('honors the last explicit default mode selected', function (): void {
    $current = new ColumnDefinition('created_at', 'timestamp');
    $current->default('ignored')->useCurrent();
    $explicit = new ColumnDefinition('updated_at', 'timestamp');
    $explicit->useCurrent()->default(null);
    $compiler = new SchemaColumnCompiler('pgsql');

    expect($compiler->compile($current))->toContain('DEFAULT CURRENT_TIMESTAMP')
        ->not->toContain("'ignored'")
        ->and($compiler->compile($explicit))->toContain('DEFAULT NULL')
        ->not->toContain('CURRENT_TIMESTAMP');
});

it('rejects invalid schema definitions before execution', function (Closure $operation): void {
    expect($operation)->toThrow(SchemaException::class);
})->with([
    'invalid identifier' => static fn() => new Blueprint('bad-name'),
    'zero string length' => static fn() => (new Blueprint('items'))->string('name', 0),
    'invalid decimal precision' => static fn() => (new Blueprint('items'))->decimal('amount', 0, 0),
    'invalid decimal scale' => static fn() => (new Blueprint('items'))->decimal('amount', 4, 5),
    'duplicate column' => static function (): void {
        $table = new Blueprint('items');
        $table->integer('id');
        $table->integer('id');
    },
    'empty index' => static fn() => (new Blueprint('items'))->index([]),
    'empty foreign key' => static fn() => (new Blueprint('items'))->foreign([]),
    'empty referenced columns' => static function (): void {
        $table = new Blueprint('items', true);
        $table->integer('parent_id');
        $table->foreign('parent_id')->references([])->on('parents');
        (new SchemaGrammar('pgsql'))->compile($table);
    },
    'foreign key without table' => static function (): void {
        $table = new Blueprint('items', true);
        $table->integer('parent_id');
        $table->foreign('parent_id');
        (new SchemaGrammar('pgsql'))->compile($table);
    },
    'unsupported foreign action' => static function (): void {
        $table = new Blueprint('items', true);
        $table->integer('parent_id');
        $table->foreign('parent_id')->on('parents')->onDelete('explode');
        (new SchemaGrammar('pgsql'))->compile($table);
    },
    'multiple primary keys' => static function (): void {
        $table = new Blueprint('items', true);
        $table->integer('first')->primary();
        $table->integer('second')->primary();
        (new SchemaGrammar('pgsql'))->compile($table);
    },
    'non-scalar default' => static function (): void {
        $column = new ColumnDefinition('payload', 'json');
        $column->default([]);
        (new SchemaColumnCompiler('pgsql'))->compile($column);
    },
    'non-finite default' => static function (): void {
        $column = new ColumnDefinition('amount', 'float');
        $column->default(INF);
        (new SchemaColumnCompiler('pgsql'))->compile($column);
    },
    'auto increment text' => static function (): void {
        $column = new ColumnDefinition('code', 'text');
        $column->autoIncrement();
        (new SchemaColumnCompiler('mysql'))->compile($column);
    },
    'sqlite auto increment without primary key' => static function (): void {
        $column = new ColumnDefinition('id', 'integer');
        $column->autoIncrement();
        (new SchemaColumnCompiler('sqlite'))->compile($column);
    },
    'unsupported column type' => static fn() => (new SchemaColumnCompiler('pgsql'))
        ->compile(new ColumnDefinition('value', 'unknown')),
    'unsupported driver' => static fn() => new SchemaGrammar('oracle'),
    'empty alter definition' => static fn() => (new SchemaGrammar('pgsql'))
        ->compile(new Blueprint('items')),
    'empty create definition' => static fn() => (new SchemaGrammar('pgsql'))
        ->compile(new Blueprint('items', true)),
    'sqlite add primary key' => static function (): void {
        $table = new Blueprint('items');
        $table->primary('id');
        (new SchemaGrammar('sqlite'))->compile($table);
    },
]);

it('rejects qualified names in leaf-only schema positions', function (): void {
    $table = new Blueprint('tenant.items', true);
    expect(fn() => $table->integer('items.id'))->toThrow(SchemaException::class)
        ->and(fn() => $table->dropColumn('items.id'))->toThrow(SchemaException::class)
        ->and(fn() => $table->renameColumn('id', 'items.new_id'))->toThrow(SchemaException::class)
        ->and(fn() => $table->dropForeign('tenant.foreign_name'))->toThrow(SchemaException::class)
        ->and(fn() => $table->dropPrimary('tenant.primary_name'))->toThrow(SchemaException::class)
        ->and(fn() => $table->renameIndex('old_index', 'tenant.new_index'))->toThrow(SchemaException::class)
        ->and(fn() => (new SchemaColumnCompiler('pgsql'))->compile(new ColumnDefinition('items.id', 'integer')))
        ->toThrow(SchemaException::class);
});

it('rejects invalid composite key definitions before compiling DDL', function (string $driver, string $invalid): void {
    $table = new Blueprint('items', true);
    $table->integer('owner_id');
    $table->integer('item_id');

    match ($invalid) {
        'arity' => $table->foreign(['owner_id', 'item_id'])->references('id')->on('parents'),
        'duplicate local' => $table->foreign(['owner_id', 'owner_id'])->references(['owner_id', 'id'])->on('parents'),
        'duplicate remote' => $table->foreign(['owner_id', 'item_id'])->references(['id', 'id'])->on('parents'),
        'missing local' => $table->foreign('missing_id')->references('id')->on('parents'),
        'qualified remote' => $table->foreign('item_id')->references('parents.id')->on('parents'),
        'duplicate index' => $table->index(['owner_id', 'owner_id']),
        'missing unique' => $table->unique(['owner_id', 'missing_id']),
        'missing primary' => $table->primary('missing_id'),
        default => throw new LogicException('Unexpected test case.'),
    };

    expect(fn(): array => (new SchemaGrammar($driver))->compile($table))->toThrow(SchemaException::class);
})->with(['mysql', 'mariadb', 'pgsql', 'sqlite', 'mssql'])->with([
    'arity', 'duplicate local', 'duplicate remote', 'missing local',
    'qualified remote', 'duplicate index', 'missing unique', 'missing primary',
]);

it('requires nullable local columns for SET NULL foreign key actions on create', function (string $driver, string $action): void {
    $table = new Blueprint('items', true);
    $table->integer('owner_id')->nullable();
    $table->integer('item_id');
    $foreign = $table->foreign(['owner_id', 'item_id'])->references(['owner_id', 'id'])->on('parents');

    if ($action === 'delete') {
        $foreign->onDelete('set null');
    } else {
        $foreign->onUpdate('set null');
    }

    $grammar = new SchemaGrammar($driver);
    expect(fn(): array => $grammar->compile($table))->toThrow(SchemaException::class, 'SET NULL requires nullable foreign key columns.');

    $valid = new Blueprint('items', true);
    $valid->integer('owner_id')->nullable();
    $valid->integer('item_id')->nullable();
    $valid->foreign(['owner_id', 'item_id'])->references(['owner_id', 'id'])->on('parents')
        ->onDelete('set null')->onUpdate('set null');
    expect($grammar->compile($valid)[0])->toContain('ON DELETE SET NULL')->toContain('ON UPDATE SET NULL');
})->with(['mysql', 'mariadb', 'pgsql', 'sqlite', 'mssql'])->with(['delete', 'update']);

it('rejects SET NULL on columns participating in a table-level primary key', function (string $driver): void {
    $table = new Blueprint('items', true);
    $table->integer('owner_id')->nullable();
    $table->integer('item_id')->nullable();
    $table->primary(['owner_id', 'item_id']);
    $table->foreign(['owner_id', 'item_id'])->references(['owner_id', 'id'])->on('parents')->onDelete('set null');

    expect(fn(): array => (new SchemaGrammar($driver))->compile($table))
        ->toThrow(SchemaException::class, 'SET NULL requires nullable foreign key columns.');
})->with(['mysql', 'mariadb', 'pgsql', 'sqlite', 'mssql']);

it('allows keys on existing columns in alter blueprints', function (string $driver): void {
    $table = new Blueprint('items');
    $table->index(['owner_id', 'item_id']);
    expect((new SchemaGrammar($driver))->compile($table))->toHaveCount(1);
})->with(['mysql', 'mariadb', 'pgsql', 'sqlite', 'mssql']);

it('rejects overlong explicit schema identifiers without truncating them', function (string $driver, int $limit): void {
    $grammar = new SchemaGrammar($driver);
    $maximum = str_repeat('a', $limit);
    $overlong = $maximum . 'b';

    $table = new Blueprint($maximum, true);
    $table->integer($maximum);
    expect($grammar->compile($table))->toHaveCount(1);

    $invalidTable = new Blueprint($overlong, true);
    $invalidTable->integer('id');
    expect(fn(): array => $grammar->compile($invalidTable))->toThrow(SchemaException::class);

    $invalidColumn = new Blueprint('items', true);
    $invalidColumn->integer($overlong);
    expect(fn(): array => $grammar->compile($invalidColumn))->toThrow(SchemaException::class);

    $invalidIndex = new Blueprint('items', true);
    $invalidIndex->integer('id');
    $invalidIndex->index('id', $overlong);
    expect(fn(): array => $grammar->compile($invalidIndex))->toThrow(SchemaException::class);
    expect(fn(): string => $grammar->compileDrop($overlong . '.items'))->toThrow(SchemaException::class);
})->with([
    'mysql' => ['mysql', 64],
    'mariadb' => ['mariadb', 64],
    'pgsql' => ['pgsql', 63],
    'mssql' => ['mssql', 128],
]);

it('uses the physical prefixed table for generated schema names', function (string $driver): void {
    $table = new Blueprint('items', true);
    $table->integer('owner_id')->index();
    $table->foreign('owner_id')->references('id')->on('owners');
    $table->unique('owner_id', 'explicit_unique');

    $first = implode(' ', (new SchemaGrammar($driver, 'one_'))->compile($table));
    $second = implode(' ', (new SchemaGrammar($driver, 'two_'))->compile($table));
    $legacy = implode(' ', (new SchemaGrammar($driver))->compile($table));

    expect($first)->toContain('one_items_owner_id_index')
        ->toContain('one_items_owner_id_foreign')
        ->toContain('explicit_unique')
        ->not->toContain('two_items_owner_id_index')
        ->and($second)->toContain('two_items_owner_id_index')
        ->toContain('two_items_owner_id_foreign')
        ->and($legacy)->toContain('items_owner_id_index')
        ->toContain('items_owner_id_foreign');
})->with(['mysql', 'mariadb', 'pgsql', 'sqlite', 'mssql']);

it('detects ambiguous generated index names before emitting any DDL', function (string $driver): void {
    $table = new Blueprint('items', true);
    $table->integer('a_b');
    $table->integer('c');
    $table->integer('a');
    $table->integer('b_c');
    $table->index(['a_b', 'c']);
    $table->index(['a', 'b_c']);
    $grammar = new SchemaGrammar($driver);

    expect(fn(): array => $grammar->compile($table))->toThrow(SchemaException::class, 'Duplicate schema object names');

    $valid = new Blueprint('items', true);
    $valid->integer('a_b');
    $valid->integer('c');
    $valid->integer('a');
    $valid->integer('b_c');
    $valid->index(['a_b', 'c']);
    $valid->index(['a', 'b_c'], 'items_second_index');
    expect($grammar->compile($valid))->toHaveCount(3);
})->with(['mysql', 'mariadb', 'pgsql', 'sqlite', 'mssql']);

it('rejects duplicate resolved foreign key names before DDL', function (): void {
    $table = new Blueprint('items', true);
    $table->integer('owner_id');
    $table->foreign('owner_id')->references('id')->on('owners');
    $table->foreign('owner_id')->references('id')->on('other_owners');

    expect(fn(): array => (new SchemaGrammar('pgsql'))->compile($table))
        ->toThrow(SchemaException::class, 'Duplicate schema object names');
});

it('bounds generated mysql index names to the vendor limit', function (): void {
    $table = new Blueprint('extremely_long_table_name_used_for_index_name_generation', true);
    $table->integer('extremely_long_column_name_used_for_index_generation')->index();

    $sql = (new SchemaGrammar('mysql'))->compile($table)[1];
    preg_match('/INDEX `([^`]+)`/', $sql, $matches);

    \PHPUnit\Framework\Assert::assertIsString($matches[1] ?? null);
    expect(strlen($matches[1]))->toBeLessThanOrEqual(64);
});

it('bounds generated PostgreSQL index and foreign key names deterministically', function (): void {
    $table = new Blueprint('long_table_name_for_schema_identifier_generation', true);
    $table->integer('long_column_name_for_schema_identifier_generation')->index();
    $table->integer('long_column_name_for_schema_identifier_generatiox')->index();
    $table->foreign('long_column_name_for_schema_identifier_generation')->references('id')->on('parents');

    $grammar = new SchemaGrammar('pgsql');
    $sql = $grammar->compile($table);
    expect($grammar->compile($table))->toBe($sql);

    preg_match('/CONSTRAINT "([^"]+)"/', $sql[0], $foreign);
    preg_match('/INDEX "([^"]+)"/', $sql[1], $first);
    preg_match('/INDEX "([^"]+)"/', $sql[2], $second);

    \PHPUnit\Framework\Assert::assertIsString($foreign[1] ?? null);
    \PHPUnit\Framework\Assert::assertIsString($first[1] ?? null);
    \PHPUnit\Framework\Assert::assertIsString($second[1] ?? null);
    foreach ([$foreign[1], $first[1], $second[1]] as $name) {
        expect(strlen($name))->toBeLessThanOrEqual(63);
    }

    expect($first[1])->not->toBe($second[1])
        ->and($foreign[1])->not->toBe($first[1]);
});

it('compiles the extended portable column catalog for every dialect', function (
    string $driver,
    array $expected,
): void {
    $table = new Blueprint('extended_types', true);
    $table->char('country_code', 2);
    $table->tinyInteger('tiny_value');
    $table->mediumInteger('medium_value');
    $table->tinyText('tiny_text');
    $table->mediumText('medium_text');
    $table->longText('long_text');
    $table->double('double_value');
    $table->time('time_value', 3);
    $table->timeTz('time_tz_value', 3);
    $table->dateTimeTz('datetime_tz_value', 3);
    $table->timestampTz('timestamp_tz_value', 3);
    $table->year('year_value');
    $table->jsonb('jsonb_value');
    $table->enum('state', ['new', "owner's"]);
    $table->ipAddress('ip_value');
    $table->macAddress('mac_value');
    $table->ulid('ulid_value');
    $table->foreignId('foreign_id');
    $table->foreignUuid('foreign_uuid');
    $table->foreignUlid('foreign_ulid');

    $sql = (new SchemaGrammar($driver))->compile($table)[0];

    foreach ($expected as $fragment) {
        expect($sql)->toContain($fragment);
    }
})->with([
    'mysql' => ['mysql', [
        '`country_code` CHAR(2)',
        '`tiny_value` TINYINT',
        '`medium_value` MEDIUMINT',
        '`tiny_text` TINYTEXT',
        '`medium_text` MEDIUMTEXT',
        '`long_text` LONGTEXT',
        '`double_value` DOUBLE',
        '`time_value` TIME(3)',
        '`time_tz_value` TIME(3)',
        '`datetime_tz_value` DATETIME(3)',
        '`timestamp_tz_value` TIMESTAMP(3)',
        '`year_value` YEAR',
        '`jsonb_value` JSON',
        "`state` ENUM('new', 'owner''s')",
        '`ip_value` VARCHAR(45)',
        '`mac_value` VARCHAR(17)',
        '`ulid_value` CHAR(26)',
        '`foreign_id` BIGINT UNSIGNED',
        '`foreign_uuid` CHAR(36)',
        '`foreign_ulid` CHAR(26)',
    ]],
    'pgsql' => ['pgsql', [
        '"country_code" CHAR(2)',
        '"tiny_value" SMALLINT',
        '"medium_value" INTEGER',
        '"tiny_text" TEXT',
        '"medium_text" TEXT',
        '"long_text" TEXT',
        '"double_value" DOUBLE PRECISION',
        '"time_value" TIME(3) WITHOUT TIME ZONE',
        '"time_tz_value" TIME(3) WITH TIME ZONE',
        '"datetime_tz_value" TIMESTAMP(3) WITH TIME ZONE',
        '"timestamp_tz_value" TIMESTAMP(3) WITH TIME ZONE',
        '"year_value" SMALLINT',
        '"jsonb_value" JSONB',
        "\"state\" VARCHAR(255) CHECK (\"state\" IN ('new', 'owner''s'))",
        '"ip_value" INET',
        '"mac_value" MACADDR',
        '"ulid_value" CHAR(26)',
        '"foreign_id" BIGINT',
        '"foreign_uuid" UUID',
        '"foreign_ulid" CHAR(26)',
    ]],
    'sqlite' => ['sqlite', [
        '"country_code" TEXT',
        '"tiny_value" INTEGER',
        '"medium_value" INTEGER',
        '"tiny_text" TEXT',
        '"medium_text" TEXT',
        '"long_text" TEXT',
        '"double_value" REAL',
        '"time_value" TEXT',
        '"time_tz_value" TEXT',
        '"datetime_tz_value" TEXT',
        '"timestamp_tz_value" TEXT',
        '"year_value" INTEGER',
        '"jsonb_value" TEXT',
        "\"state\" TEXT CHECK (\"state\" IN ('new', 'owner''s'))",
        '"ip_value" TEXT',
        '"mac_value" TEXT',
        '"ulid_value" TEXT',
        '"foreign_id" INTEGER',
        '"foreign_uuid" TEXT',
        '"foreign_ulid" TEXT',
    ]],
]);

it('compiles increment aliases and explicit unsigned helpers', function (
    string $driver,
    string $tinyIncrement,
    string $mediumIncrement,
    string $smallIncrement,
): void {
    $compiler = new SchemaColumnCompiler($driver);

    expect($compiler->compile((new Blueprint('items'))->tinyIncrements()))->toContain($tinyIncrement)
        ->and($compiler->compile((new Blueprint('items'))->mediumIncrements()))->toContain($mediumIncrement)
        ->and($compiler->compile((new Blueprint('items'))->smallIncrements()))->toContain($smallIncrement);

    $table = new Blueprint('unsigned_values', true);
    $table->unsignedTinyInteger('tiny_value');
    $table->unsignedSmallInteger('small_value');
    $table->unsignedMediumInteger('medium_value');
    $table->unsignedInteger('integer_value');
    $table->unsignedBigInteger('big_value');
    $sql = (new SchemaGrammar($driver))->compile($table)[0];

    expect(substr_count($sql, ' UNSIGNED'))->toBe($driver === 'mysql' ? 5 : 0);
})->with([
    'mysql' => ['mysql', 'TINYINT UNSIGNED', 'MEDIUMINT UNSIGNED', 'SMALLINT UNSIGNED'],
    'pgsql' => ['pgsql', 'SMALLSERIAL', 'SERIAL', 'SMALLSERIAL'],
    'sqlite' => ['sqlite', 'INTEGER PRIMARY KEY AUTOINCREMENT', 'INTEGER PRIMARY KEY AUTOINCREMENT', 'INTEGER PRIMARY KEY AUTOINCREMENT'],
]);

it('compiles driver-specific set spatial and vector types explicitly', function (): void {
    $mysql = new Blueprint('mysql_special', true);
    $mysql->set('flags', ['one', 'two']);
    $mysql->geometry('location', 'point', 4326);
    $mysqlSql = (new SchemaGrammar('mysql'))->compile($mysql)[0];

    $pgsql = new Blueprint('pgsql_special', true);
    $pgsql->geometry('location', 'point', 3857);
    $pgsql->geography('world_location', 'point', 4326);
    $pgsql->vector('embedding', 768);
    $pgsqlSql = (new SchemaGrammar('pgsql'))->compile($pgsql)[0];

    expect($mysqlSql)->toContain("SET('one', 'two')")
        ->toContain('POINT SRID 4326')
        ->and($pgsqlSql)->toContain('GEOMETRY(POINT, 3857)')
        ->toContain('GEOGRAPHY(POINT, 4326)')
        ->toContain('VECTOR(768)');
});

it('rejects unavailable driver-specific column types', function (
    string $driver,
    Closure $definition,
    string $operation,
): void {
    $table = new Blueprint('unsupported_types', true);
    $definition($table);

    expect(fn(): array => (new SchemaGrammar($driver))->compile($table))
        ->toThrow(SchemaException::class, $operation);
})->with([
    'mysql geography' => ['mysql', static fn(Blueprint $table) => $table->geography('location'), 'geography'],
    'mysql vector' => ['mysql', static fn(Blueprint $table) => $table->vector('embedding', 3), 'vector'],
    'pgsql set' => ['pgsql', static fn(Blueprint $table) => $table->set('flags', ['one']), 'set'],
    'sqlite geometry' => ['sqlite', static fn(Blueprint $table) => $table->geometry('location'), 'geometry'],
    'sqlite geography' => ['sqlite', static fn(Blueprint $table) => $table->geography('location'), 'geography'],
    'sqlite vector' => ['sqlite', static fn(Blueprint $table) => $table->vector('embedding', 3), 'vector'],
]);

it('compiles expression defaults generated columns and timestamp update behavior', function (): void {
    $mysql = new Blueprint('generated_values', true);
    $mysql->json('payload')->default(Expression::make('JSON_ARRAY()'));
    $mysql->integer('total')->virtualAs('price * quantity');
    $mysql->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
    $mysqlSql = (new SchemaGrammar('mysql'))->compile($mysql)[0];

    $pgsql = new Blueprint('generated_values', true);
    $pgsql->integer('total')->storedAs(Expression::make('price * quantity'));
    $pgsqlSql = (new SchemaGrammar('pgsql'))->compile($pgsql)[0];

    expect($mysqlSql)->toContain('DEFAULT JSON_ARRAY()')
        ->toContain('GENERATED ALWAYS AS (price * quantity) VIRTUAL')
        ->toContain('DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP')
        ->and($pgsqlSql)->toContain('GENERATED ALWAYS AS (price * quantity) STORED');
});

it('compiles change column operations per supported dialect', function (): void {
    $mysql = new Blueprint('users');
    $mysql->string('name', 500)->nullable()->change();
    $pgsql = new Blueprint('users');
    $pgsql->string('name', 500)->default('unknown')->change();

    expect((new SchemaGrammar('mysql'))->compile($mysql))->toBe([
        'ALTER TABLE `users` MODIFY COLUMN `name` VARCHAR(500) NULL',
    ])->and((new SchemaGrammar('pgsql'))->compile($pgsql))->toBe([
        'ALTER TABLE "users" ALTER COLUMN "name" TYPE VARCHAR(500)',
        'ALTER TABLE "users" ALTER COLUMN "name" SET NOT NULL',
        'ALTER TABLE "users" ALTER COLUMN "name" SET DEFAULT \'unknown\'',
    ]);

    $sqlite = new Blueprint('users');
    $sqlite->string('name')->change();
    expect(fn(): array => (new SchemaGrammar('sqlite'))->compile($sqlite))
        ->toThrow(SchemaException::class, 'change column');
});

it('compiles schema convenience columns and their drop operations', function (): void {
    $create = new Blueprint('users', true);
    $create->timestamps(3);
    $create->softDeletes();
    $create->softDeletesTz('archived_at');
    $create->rememberToken();

    expect((new SchemaGrammar('pgsql'))->compile($create)[0])
        ->toContain('"created_at" TIMESTAMP(3) WITHOUT TIME ZONE NULL')
        ->toContain('"updated_at" TIMESTAMP(3) WITHOUT TIME ZONE NULL')
        ->toContain('"deleted_at" TIMESTAMP WITHOUT TIME ZONE NULL')
        ->toContain('"archived_at" TIMESTAMP WITH TIME ZONE NULL')
        ->toContain('"remember_token" VARCHAR(100) NULL');

    $timezoneCreate = new Blueprint('audits', true);
    $timezoneCreate->timestampsTz(3);
    expect((new SchemaGrammar('pgsql'))->compile($timezoneCreate)[0])
        ->toContain('"created_at" TIMESTAMP(3) WITH TIME ZONE NULL')
        ->toContain('"updated_at" TIMESTAMP(3) WITH TIME ZONE NULL');

    $alter = new Blueprint('users');
    $alter->dropTimestamps();
    $alter->dropSoftDeletes();
    $alter->dropRememberToken();

    expect((new SchemaGrammar('pgsql'))->compile($alter))->toHaveCount(4);
});

it('compiles primary unique and index lifecycle commands per dialect', function (): void {
    $mysql = new Blueprint('users');
    $mysql->dropPrimary();
    $mysql->dropUnique('users_email_unique');
    $mysql->renameIndex('users_name_index', 'users_display_name_index');

    expect((new SchemaGrammar('mysql'))->compile($mysql))->toBe([
        'ALTER TABLE `users` DROP PRIMARY KEY',
        'DROP INDEX `users_email_unique` ON `users`',
        'ALTER TABLE `users` RENAME INDEX `users_name_index` TO `users_display_name_index`',
    ]);

    $pgsql = new Blueprint('users');
    $pgsql->dropPrimary();
    $pgsql->dropUnique('users_email_unique');
    $pgsql->renameIndex('users_name_index', 'users_display_name_index');

    expect((new SchemaGrammar('pgsql'))->compile($pgsql))->toBe([
        'ALTER TABLE "users" DROP CONSTRAINT "users_pkey"',
        'DROP INDEX "users_email_unique"',
        'ALTER INDEX "users_name_index" RENAME TO "users_display_name_index"',
    ]);
});

it('rejects unsupported sqlite key and index lifecycle commands', function (Closure $definition): void {
    $table = new Blueprint('users');
    $definition($table);

    expect(fn(): array => (new SchemaGrammar('sqlite'))->compile($table))
        ->toThrow(SchemaException::class);
})->with([
    'drop primary' => static fn(Blueprint $table) => $table->dropPrimary(),
    'rename index' => static fn(Blueprint $table) => $table->renameIndex('old_index', 'new_index'),
]);

it('validates extended type parameters and generated modifiers', function (Closure $operation): void {
    expect($operation)->toThrow(SchemaException::class);
})->with([
    'empty enum' => static fn() => (new Blueprint('items'))->enum('state', []),
    'duplicate enum' => static fn() => (new Blueprint('items'))->enum('state', ['one', 'one']),
    'empty set value' => static fn() => (new Blueprint('items'))->set('state', ['']),
    'invalid char length' => static fn() => (new Blueprint('items'))->char('code', 0),
    'invalid temporal precision' => static fn() => (new Blueprint('items'))->timestamp('created_at', 7),
    'invalid vector dimension' => static fn() => (new Blueprint('items'))->vector('embedding', 0),
    'invalid spatial subtype' => static fn() => (new Blueprint('items'))->geometry('point', 'bad type'),
    'negative srid' => static fn() => (new Blueprint('items'))->geometry('point', 'point', -1),
    'empty generated expression' => static fn() => (new Blueprint('items'))->integer('total')->storedAs(''),
    'current on non-temporal' => static function (): void {
        $table = new Blueprint('items', true);
        $table->integer('count')->useCurrent();
        (new SchemaGrammar('mysql'))->compile($table);
    },
    'pgsql virtual generated' => static function (): void {
        $table = new Blueprint('items', true);
        $table->integer('count')->virtualAs('first + second');
        (new SchemaGrammar('pgsql'))->compile($table);
    },
    'pgsql current on update' => static function (): void {
        $table = new Blueprint('items', true);
        $table->timestamp('updated_at')->useCurrentOnUpdate();
        (new SchemaGrammar('pgsql'))->compile($table);
    },
]);

it('uses only validated identifier components in SQL Server native rename literals', function (): void {
    $dialect = new \Infocyph\DBLayer\Schema\Dialect\SQLServerSchemaDialect();
    expect($dialect->compileRenameColumn('dbo.items', 'old_name', 'new_name'))->toBe("EXEC sp_rename N'dbo.items.old_name', N'new_name', N'COLUMN'")
        ->and($dialect->compileRenameIndex('dbo.items', 'old_index', 'new_index'))->toBe("EXEC sp_rename N'dbo.items.old_index', N'new_index', N'INDEX'");
    foreach (["dbo.items'; DROP TABLE items;--", 'dbo..items', "dbo.items\n"] as $invalid) {
        expect(fn(): string => $dialect->compileRenameColumn($invalid, 'old_name', 'new_name'))->toThrow(SchemaException::class)
            ->and(fn(): string => $dialect->compileRenameIndex($invalid, 'old_name', 'new_name'))->toThrow(SchemaException::class)
            ->and(fn(): string => $dialect->compileRenameTable($invalid, 'new_name'))->toThrow(SchemaException::class);
    }
    expect(fn(): string => $dialect->compileRenameColumn('dbo.items', "old_name'", 'new_name'))->toThrow(SchemaException::class)
        ->and(fn(): string => $dialect->compileRenameIndex('dbo.items', 'old_name', 'dbo.new_name'))->toThrow(SchemaException::class);
});
