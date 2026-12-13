<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema\Dialect;

final class MySQLSchemaDialect extends AbstractMySqlSchemaDialect
{
    /** @throws \Infocyph\DBLayer\Exceptions\SchemaException */
    #[\Override]
    public function compileDropCheck(string $table, string $name): string
    {
        return sprintf('ALTER TABLE %s DROP CHECK %s', $this->wrap($table), $this->wrap($name));
    }

    #[\Override]
    public function name(): string
    {
        return 'mysql';
    }
}
