<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Tests\Fixtures;

use Infocyph\DBLayer\Query\Repository;
use Infocyph\DBLayer\Repository\TableRepository;

/**
 * @property string|null $name
 * @property string|null $email
 * @property int|null $active
 * @property-read string|null $deleted_at
 */
class TableRepositoryBoundUser extends TableRepository
{
    protected static ?string $connection = 'table_repository_conn';

    protected static array $creatable = ['email', 'name', 'active'];

    protected static string $table = 'users';

    protected static array $updatable = ['name', 'active'];

    public static int $constructions = 0;

    /**
     * @param array<string,mixed> $attributes
     * @throws \InvalidArgumentException
     */
    public function __construct(array $attributes = [])
    {
        self::$constructions++;
        parent::__construct($attributes);
    }

    #[\Override]
    protected static function casts(): array
    {
        return ['active' => 'integer'];
    }

    #[\Override]
    protected static function configureRepository(Repository $repository): Repository
    {
        return $repository->forTenant(10)->enableSoftDeletes();
    }
}
