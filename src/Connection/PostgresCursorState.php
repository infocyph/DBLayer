<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection;

use PDO;

/** @internal */
final class PostgresCursorState
{
    public bool $ownsTransaction = false;

    public ?PDO $pdo = null;
}
