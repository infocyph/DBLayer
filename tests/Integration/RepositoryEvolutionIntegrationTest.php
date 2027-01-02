<?php

declare(strict_types=1);

use Infocyph\ArrayKit\Collection\Collection;
use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Query\QueryBuilder;
use Infocyph\DBLayer\Repository\Relation;
use Infocyph\DBLayer\Repository\RelationDefinition;
use Infocyph\DBLayer\Repository\RepositoryQuery;
use Infocyph\DBLayer\Repository\TableRepository;

final class RepositoryMatrixPost extends TableRepository
{
    protected static ?string $connection = 'repository_evolution_matrix';

    protected static array $creatable = ['title', 'active'];

    protected static string $createdAt = 'created_on';

    protected static array $defaults = ['active' => true];

    protected static int $perPage = 1;

    protected static string $primaryKey = 'post_key';

    protected static string $table = 'repository_matrix_posts';

    protected static bool $timestamps = true;

    protected static array $updatable = ['title', 'active'];

    protected static string $updatedAt = 'updated_on';

    #[\Override]
    protected static function casts(): array
    {
        return ['active' => 'bool'];
    }

    /** @return array<string,callable(QueryBuilder):void> */
    #[\Override]
    protected static function globalScopes(): array
    {
        return [
            'active' => static function (QueryBuilder $query): void {
                $query->where('active', '=', true);
            },
        ];
    }

    /**
     * @return array<string,RelationDefinition>
     * @throws \InvalidArgumentException
     */
    #[\Override]
    protected static function relations(): array
    {
        return [
            'labels' => Relation::belongsToMany(RepositoryMatrixLabel::class, 'repository_matrix_pivot', 'post_id', 'label_id', 'post_key')
                ->wherePivot('enabled', 1)
                ->wherePivot('tenant_id', 7)
                ->withPivot('rank_score')
                ->orderByPivot('rank_score'),
            'comments' => Relation::hasMany(
                RepositoryMatrixComment::class,
                foreignKey: 'post_id',
                localKey: 'post_key',
            ),
        ];
    }
}

final class RepositoryMatrixComment extends TableRepository
{
    protected static ?string $connection = 'repository_evolution_matrix';

    protected static array $creatable = ['post_id', 'score'];

    protected static string $table = 'repository_matrix_comments';

    protected static array $updatable = ['score'];

    /** @throws InvalidArgumentException */
    #[\Override]
    protected static function relations(): array
    {
        return ['votes' => Relation::hasMany(RepositoryMatrixVote::class, 'comment_id')];
    }
}

final class RepositoryMatrixInvoice extends TableRepository
{
    protected static ?string $connection = 'repository_evolution_matrix';

    protected static array $primaryKeys = ['tenant_id', 'invoice_number'];

    protected static string $table = 'repository_matrix_invoices';

    #[\Override]
    protected static function casts(): array
    {
        return ['tenant_id' => 'int', 'invoice_number' => 'int'];
    }

    /** @throws InvalidArgumentException */
    #[\Override]
    protected static function relations(): array
    {
        return [
            'items' => Relation::hasMany(RepositoryMatrixInvoiceItem::class, 'invoice_number', 'invoice_number')
                ->onKeys(['tenant_id', 'invoice_number'], ['tenant_id', 'invoice_number']),
        ];
    }
}

final class RepositoryMatrixInvoiceItem extends TableRepository
{
    protected static ?string $connection = 'repository_evolution_matrix';

    protected static string $table = 'repository_matrix_invoice_items';
}

final class RepositoryMatrixLabel extends TableRepository
{
    protected static ?string $connection = 'repository_evolution_matrix';

    protected static string $table = 'repository_matrix_labels';

    /** @return array<string,callable(QueryBuilder):void> */
    #[\Override]
    protected static function globalScopes(): array
    {
        return ['visible' => static function (QueryBuilder $query): void {
            $query->where('visible', 1);
        }];
    }
}

final class RepositoryMatrixVote extends TableRepository
{
    protected static ?string $connection = 'repository_evolution_matrix';

    protected static string $table = 'repository_matrix_votes';

    /** @return array<string,callable(QueryBuilder):void> */
    #[\Override]
    protected static function globalScopes(): array
    {
        return ['visible' => static function (QueryBuilder $query): void {
            $query->where('visible', 1);
        }];
    }
}

final readonly class RepositoryMatrixPostData
{
    public function __construct(
        public int $post_key,
        public string $title,
        public bool $active,
    ) {}
}

/**
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \InvalidArgumentException
 * @throws \Infocyph\DBLayer\Exceptions\SecurityException
 * @throws \Throwable
 */
function setupRepositoryEvolutionMatrix(string $driver): void
{
    DB::setSecurityDefaults([], false);
    dblayerAddConnectionForDriver($driver, 'repository_evolution_matrix');
    $schemaDriver = dblayerConnectionDriver('repository_evolution_matrix');

    dblayerDropTable('repository_matrix_comments', 'repository_evolution_matrix');
    dblayerDropTable('repository_matrix_posts', 'repository_evolution_matrix');

    $booleanType = match ($schemaDriver) {
        'pgsql' => 'boolean',
        'mssql' => 'bit',
        default => 'integer',
    };

    DB::statement(
        sprintf(
            'create table repository_matrix_posts (
                %s,
                title %s not null unique,
                active %s not null,
                tenant_id INTEGER NOT NULL DEFAULT 7,
                created_on %s not null,
                updated_on %s not null
            )',
            dblayerAutoIncrementPrimaryKey($schemaDriver, 'post_key'),
            dblayerStringType($schemaDriver, 191),
            $booleanType,
            dblayerDateTimeType($schemaDriver),
            dblayerDateTimeType($schemaDriver),
        ),
        [],
        'repository_evolution_matrix',
    );
    DB::statement(
        sprintf(
            'create table repository_matrix_comments (
                %s,
                post_id integer not null,
                score integer not null
            )',
            dblayerAutoIncrementPrimaryKey($schemaDriver),
        ),
        [],
        'repository_evolution_matrix',
    );
}

it('keeps repository query semantics and relation features portable across drivers', function (string $driver): void {
    setupRepositoryEvolutionMatrix($driver);

    DB::table('repository_matrix_posts', 'repository_evolution_matrix')->insert([
        'title' => 'Hidden',
        'active' => false,
        'created_on' => '2026-01-01 00:00:00',
        'updated_on' => '2026-01-01 00:00:00',
    ]);
    $post = RepositoryMatrixPost::create(['title' => 'Published']);
    $postKey = dblayerTestInt($post['post_key']);

    RepositoryMatrixComment::bulkInsert([
        ['post_id' => $postKey, 'score' => 3],
        ['post_id' => $postKey, 'score' => 7],
    ]);

    $direct = RepositoryMatrixPost::get()->toArray();
    $fluent = RepositoryMatrixPost::query()->get()->toArray();
    $found = RepositoryMatrixPost::query()->find($postKey);
    $many = RepositoryMatrixPost::query()->findMany([$postKey]);
    $cursorRows = iterator_to_array(RepositoryMatrixPost::query()->cursor(), false);
    $streamRows = iterator_to_array(RepositoryMatrixPost::query()->stream(), false);

    \PHPUnit\Framework\Assert::assertIsArray($direct[0]);
    \PHPUnit\Framework\Assert::assertIsArray($cursorRows[0]);
    \PHPUnit\Framework\Assert::assertIsArray($streamRows[0]);
    dblayerAssertRuntimeType(RepositoryMatrixPost::query(), RepositoryQuery::class);
    dblayerAssertRuntimeType(RepositoryMatrixPost::builder(), QueryBuilder::class);
    dblayerAssertRuntimeType($many, Collection::class);
    expect(RepositoryMatrixPost::definition()->connection)->toBe('repository_evolution_matrix')
        ->and($direct)->toBe($fluent)
        ->and($direct)->toHaveCount(1)
        ->and($direct[0]['active'])->toBeTrue()
        ->and($found['post_key'] ?? null)->toBe($postKey)
        ->and($many->count())->toBe(1)
        ->and($cursorRows[0]['active'] ?? null)->toBeTrue()
        ->and($streamRows[0]['active'] ?? null)->toBeTrue()
        ->and(RepositoryMatrixPost::query()->pluck('title'))->toBe(['Published'])
        ->and(RepositoryMatrixPost::query()->map(
            static function (array $row): string {
                \PHPUnit\Framework\Assert::assertIsString($row['title']);

                return $row['title'];
            },
        )->toArray())->toBe(['Published']);

    $dto = RepositoryMatrixPost::query()->firstInto(RepositoryMatrixPostData::class);
    $dtos = RepositoryMatrixPost::query()->mapInto(RepositoryMatrixPostData::class);

    \PHPUnit\Framework\Assert::assertInstanceOf(RepositoryMatrixPostData::class, $dto);
    expect($dto->post_key)->toBe($postKey)
        ->and($dtos->count())->toBe(1);

    $aggregate = RepositoryMatrixPost::query()
        ->with('comments')
        ->withCount('comments')
        ->withExists('comments')
        ->withSum('comments', 'score')
        ->withAvg('comments', 'score')
        ->withMin('comments', 'score')
        ->withMax('comments', 'score')
        ->first();

    \PHPUnit\Framework\Assert::assertIsArray($aggregate);
    \PHPUnit\Framework\Assert::assertIsNumeric($aggregate['comments_avg_score'] ?? null);
    expect($aggregate['comments'] ?? null)->toHaveCount(2)
        ->and($aggregate['comments_count'] ?? null)->toBe(2)
        ->and($aggregate['comments_exists'] ?? null)->toBeTrue()
        ->and(dblayerTestInt($aggregate['comments_sum_score'] ?? null))->toBe(10)
        ->and((float) $aggregate['comments_avg_score'])->toBe(5.0)
        ->and(dblayerTestInt($aggregate['comments_min_score'] ?? null))->toBe(3)
        ->and(dblayerTestInt($aggregate['comments_max_score'] ?? null))->toBe(7)
        ->and(RepositoryMatrixPost::query()->whereHas('comments')->count())->toBe(1)
        ->and(RepositoryMatrixPost::query()->whereRelation('comments', 'score', '>', 5)->count())->toBe(1)
        ->and(RepositoryMatrixPost::query()->paginate()->perPage())->toBe(1)
        ->and(RepositoryMatrixPost::query()->simplePaginate()->perPage())->toBe(1)
        ->and(RepositoryMatrixPost::query()->cursorPaginate()->perPage())->toBe(1);

    expect(RepositoryMatrixPost::query()->withoutGlobalScope('active')->count())->toBe(2)
        ->and(RepositoryMatrixPost::query()->count())->toBe(1);

    expect(RepositoryMatrixPost::upsert(
        ['title' => 'Published', 'active' => true],
        ['title'],
        ['active'],
    ))->toBeTrue();

    $connection = RepositoryMatrixPost::connection();
    $connection->begin();
    RepositoryMatrixPost::create(['title' => 'Rolled back']);
    $connection->rollBack();

    expect(RepositoryMatrixPost::query()->where('title', '=', 'Rolled back')->exists())->toBeFalse();
})->with('dblayer_drivers');

it('shares strict claims with table metadata and prevents fluent OR from bypassing write scope', function (string $driver): void {
    setupRepositoryEvolutionMatrix($driver);
    $hidden = RepositoryMatrixPost::withoutGlobalScope('active')->create(['title' => 'Hidden', 'active' => false]);
    $created = RepositoryMatrixPost::query()->firstOrCreate(['title' => 'Visible']);
    $id = dblayerTestInt($created['post_key']);
    $hiddenId = dblayerTestInt($hidden['post_key']);
    expect($created['active'])->toBeTrue()
        ->and($created['created_on'])->not->toBeNull()
        ->and(fn() => RepositoryMatrixPost::query()->firstOrCreate(['title' => 'Forbidden'], ['updated_on' => '2026-01-02']))
        ->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class, 'not creatable')
        ->and(RepositoryMatrixPost::query()->apply(static function (QueryBuilder $query) use ($hiddenId): void {
            $query->where('title', 'missing')->orWhere('post_key', '=', $hiddenId);
        })->delete())->toBe(0)
        ->and(RepositoryMatrixPost::query()->where('title', 'different')->updateById($id, ['title' => 'Wrong']))->toBe(0)
        ->and(fn() => RepositoryMatrixPost::query()->where('title', 'different')->updateOrCreate(['title' => 'Visible'], ['active' => true]))
        ->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class, 'No visible record')
        ->and(RepositoryMatrixPost::query()->find($id)['title'] ?? null)->toBe('Visible')
        ->and(RepositoryMatrixPost::withoutGlobalScope('active')->find($hiddenId)['title'] ?? null)->toBe('Hidden');
})->with('dblayer_drivers');

it('matches complete composite keys in lookup persistence deletion and relation loading', function (string $driver): void {
    dblayerAddConnectionForDriver($driver, 'repository_evolution_matrix');
    $connection = RepositoryMatrixInvoice::connection();
    $invoices = RepositoryMatrixInvoice::table();
    $items = RepositoryMatrixInvoiceItem::table();
    dblayerDropTable($items, 'repository_evolution_matrix');
    dblayerDropTable($invoices, 'repository_evolution_matrix');
    $connection->statement("CREATE TABLE $invoices (tenant_id INTEGER NOT NULL, invoice_number INTEGER NOT NULL, total INTEGER NOT NULL, PRIMARY KEY (tenant_id, invoice_number))");
    $connection->statement("CREATE TABLE $items (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, invoice_number INTEGER NOT NULL, amount INTEGER NOT NULL)");

    $native = ['tenant_id' => 4, 'invoice_number' => 12];
    $other = ['tenant_id' => 7, 'invoice_number' => 12];
    $connection->table($invoices)->insert([$native + ['total' => 20], $other + ['total' => 70]]);
    $connection->table($items)->insert([
        $native + ['id' => 21, 'amount' => 20],
        $other + ['id' => 22, 'amount' => 70],
    ]);
    $repo = RepositoryMatrixInvoice::query();
    expect(fn() => $repo->find(['invoice_number' => 12]))->toThrow(InvalidArgumentException::class, 'composite key')
        ->and(dblayerTestInt($repo->find(array_reverse($native))['total'] ?? null))->toBe(20)
        ->and(array_column($repo->findMany([$other, $native], ['total'])->toArray(), 'total'))
        ->toEqual([70, 20])
        ->and($repo->where('tenant_id', 7)->updateById($native, ['total' => 200]))->toBe(0)
        ->and(RepositoryMatrixInvoice::query()->updateOrCreate($native, ['total' => 21])['total'])->toEqual(21)
        ->and(RepositoryMatrixInvoice::query()->whereHas('items', static function (QueryBuilder $query): void {
            $query->where('amount', 70);
        })->pluck('tenant_id'))
        ->toEqual([7]);

    $row = RepositoryMatrixInvoice::query()->with('items')->withCount('items')->find($native, ['total']);
    $items = $row['items'] ?? null;
    \PHPUnit\Framework\Assert::assertIsArray($items);
    expect($row['items_count'] ?? null)->toBe(1)
        ->and(array_column($items, 'id'))->toEqual([21])
        ->and(RepositoryMatrixInvoice::query()->deleteById($native))->toBe(1)
        ->and(RepositoryMatrixInvoice::query()->find($native))->toBeNull()
        ->and(RepositoryMatrixInvoice::query()->find($other)['total'] ?? null)->toEqual(70);
})->with('dblayer_drivers');

it('synchronizes an explicitly filtered pivot atomically and preserves endpoint policy', function (string $driver): void {
    setupRepositoryEvolutionMatrix($driver);
    $connection = RepositoryMatrixPost::connection();
    $labels = RepositoryMatrixLabel::table();
    $pivot = 'repository_matrix_pivot';
    dblayerDropTable($pivot, 'repository_evolution_matrix');
    dblayerDropTable($labels, 'repository_evolution_matrix');
    $connection->statement("CREATE TABLE $labels (id INTEGER PRIMARY KEY, visible INTEGER NOT NULL, tenant_id INTEGER NOT NULL DEFAULT 7)");
    $connection->statement("CREATE TABLE $pivot (
        post_id INTEGER NOT NULL, label_id INTEGER NOT NULL, enabled INTEGER NOT NULL, rank_score INTEGER NOT NULL,
        tenant_id INTEGER NOT NULL DEFAULT 7,
        PRIMARY KEY (post_id, label_id, enabled, tenant_id), CHECK (rank_score >= 0)
    )");
    $parent = dblayerTestInt(RepositoryMatrixPost::create(['title' => 'Pivot owner'])['post_key']);
    $connection->table($labels)->insert([['id' => 1, 'visible' => 1], ['id' => 2, 'visible' => 1], ['id' => 3, 'visible' => 0]]);
    $connection->table($labels)->insert(['id' => 4, 'visible' => 1, 'tenant_id' => 8]);
    $connection->table($pivot)->insert(['post_id' => $parent, 'label_id' => 1, 'enabled' => 0, 'rank_score' => 99]);

    $query = RepositoryMatrixPost::query();
    $query->repository()->forTenant(7);
    expect($query->attach('labels', $parent, 1, ['rank_score' => 2]))->toBeTrue()
        ->and($query->attach('labels', $parent, 1, ['rank_score' => 3]))->toBeFalse()
        ->and($query->attach('labels', $parent, 2, ['rank_score' => 1]))->toBeTrue()
        ->and(fn() => $query->attach('labels', $parent, 3, ['rank_score' => 1]))
        ->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class, 'No visible record')
        ->and(fn() => $query->attach('labels', $parent, 4, ['rank_score' => 1]))
        ->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class, 'No visible record')
        ->and(fn() => $query->updatePivot('labels', $parent, 1, ['enabled' => 0]))->toThrow(InvalidArgumentException::class)
        ->and(RepositoryMatrixPost::query()->withCount('labels')->with('labels')->first()['labels_count'] ?? null)->toBe(2);
    expect($query->sync('labels', $parent, [2 => ['rank_score' => 8]]))->toBe(['attached' => 0, 'detached' => 1, 'updated' => 1])
        ->and($connection->table($pivot)->count())->toBe(2);
    expect(fn() => $query->sync('labels', $parent, [2 => ['rank_score' => 9], 1 => ['rank_score' => -4]]))
        ->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class)
        ->and(dblayerTestInt($connection->table($pivot)->where('enabled', 1)->value('rank_score')))->toBe(8)
        ->and(RepositoryMatrixPost::query()->whereHas('labels')->count())->toBe(1)
        ->and($query->detach('labels', $parent, 2))->toBe(1)
        ->and($connection->table($pivot)->count())->toBe(1);
})->with('dblayer_drivers');

it('filters and aggregates nested descendants through the same native scopes', function (string $driver): void {
    setupRepositoryEvolutionMatrix($driver);
    $connection = RepositoryMatrixPost::connection();
    $votes = RepositoryMatrixVote::table();
    dblayerDropTable($votes, 'repository_evolution_matrix');
    $connection->statement("CREATE TABLE $votes (id INTEGER PRIMARY KEY, comment_id INTEGER NOT NULL, points INTEGER NOT NULL, visible INTEGER NOT NULL)");
    $post = RepositoryMatrixPost::create(['title' => 'With descendants']);
    RepositoryMatrixPost::create(['title' => 'Without descendants']);
    $comment = RepositoryMatrixComment::create(['post_id' => $post['post_key'], 'score' => 4]);
    $connection->table($votes)->insert([
        ['id' => 1, 'comment_id' => $comment['id'], 'points' => 12, 'visible' => 1],
        ['id' => 2, 'comment_id' => $comment['id'], 'points' => 40, 'visible' => 0],
        ['id' => 3, 'comment_id' => $comment['id'], 'points' => 23, 'visible' => 1],
    ]);
    $query = RepositoryMatrixPost::query()
        ->whereHas('comments.votes', static function (QueryBuilder $builder): void {
            $builder->where('points', '>', 15);
        })
        ->withCount('comments.votes')
        ->withSum('comments.votes', 'points');
    $found = $query->first(['title']);
    expect($found['title'] ?? null)->toBe('With descendants')
        ->and($found['comments_votes_count'] ?? null)->toBe(2)
        ->and(dblayerTestInt($found['comments_votes_sum_points'] ?? null))->toBe(35)
        ->and(RepositoryMatrixPost::query()->whereDoesntHave('comments.votes')->pluck('title'))->toBe(['Without descendants'])
        ->and(RepositoryMatrixPost::query()->whereRelation('comments.votes', 'points', 40)->count())->toBe(0);
})->with('dblayer_drivers');

it('returns a native repository insert projection only on capable writers', function (string $driver): void {
    setupRepositoryEvolutionMatrix($driver);
    $query = RepositoryMatrixPost::query();
    if (!RepositoryMatrixPost::connection()->capabilities()->supportsReturning) {
        expect(fn() => $query->insertReturning(['title' => 'Native projection'], 'title'))
            ->toThrow(InvalidArgumentException::class, 'requires native returning')
            ->and($query->exists())->toBeFalse();

        return;
    }

    expect($query->insertReturning(['title' => 'Native projection'], 'title'))->toBe(['title' => 'Native projection'])
        ->and($query->first()['active'] ?? null)->toBeTrue();
})->with('dblayer_drivers');
