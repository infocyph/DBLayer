<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\Dialect\SchemaDialect;

/** @internal */
final class NetworkCheckExpectations
{
    /**
     * @return list<array{name:?string,expression:string}>
     * @throws SchemaException
     */
    public static function compile(Blueprint $blueprint, SchemaDialect $dialect, SchemaColumnCompiler $compiler): array
    {
        if ($dialect->isSqlite() || !$blueprint->creating) {
            throw SchemaException::unsupported($dialect->name(), 'network CREATE CHECK expectations');
        }
        $checks = [];
        foreach ($blueprint->columns() as $column) {
            foreach ($compiler->checkExpressions($column) as $expression) {
                $checks[] = ['name' => null, 'expression' => $expression];
            }
            if ($dialect->name() === 'mariadb' && in_array($column->type, ['json', 'jsonb'], true)) {
                $checks[] = ['name' => null, 'expression' => 'json_valid(' . $dialect->wrap($column->name) . ')'];
            }
        }
        foreach ($blueprint->checks() as $name => $predicate) {
            $checks[] = ['name' => $name, 'expression' => $predicate->compile($dialect)];
        }

        return $checks;
    }
}
