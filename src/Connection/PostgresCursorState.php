<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Connection;

use PDO;

/** @internal */
final class PostgresCursorState
{
    public ?PDO $pdo = null;

    public bool $ownsTransaction = false;
}
