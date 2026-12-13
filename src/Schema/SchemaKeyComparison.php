<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Exceptions\SchemaException;

/** @internal */
final class SchemaKeyComparison
{
    /**
     * @param list<string> $actual
     * @param list<string> $expected
     * @return list<array{attribute:string,expected:list<string>,actual:list<string>}>
     * @throws SchemaException
     */
    public static function primary(array $actual, array $expected): array
    {
        self::validateColumns($expected);

        return $actual === $expected ? [] : [
            ['attribute' => 'primaryKeyColumns', 'expected' => $expected, 'actual' => $actual],
        ];
    }

    /**
     * @param list<string> $columns
     * @throws SchemaException
     */
    private static function validateColumns(array $columns): void
    {
        if (!array_is_list($columns) || count(array_unique($columns)) !== count($columns)) {
            throw SchemaException::invalid('Expected key columns must be an ordered list of distinct names.');
        }
        foreach ($columns as $column) {
            Blueprint::assertUnqualifiedIdentifier($column);
        }
    }
}
