<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Exceptions\SchemaException;

/** @internal */
final class SchemaKeyComparison
{
    /**
     * Compare the observable definition of a named simple index.
     *
     * @param list<array{index:string,ordinal:int,column:?string,unique:bool,primary:bool,included:bool,partial:bool,usable:?bool,prefixLength:?int}> $members
     * @param array<array-key,mixed> $expected
     * @return list<array{attribute:string,expected:bool|list<string|null>,actual:bool|list<string|null>|null}>
     * @throws SchemaException
     */
    public static function index(array $members, string $index, array $expected, bool $unique, bool $requireUsable): array
    {
        Blueprint::assertUnqualifiedIdentifier($index);
        self::validateColumns($expected);
        if ($expected === []) {
            throw SchemaException::invalid('Expected index columns cannot be empty.');
        }
        $rows = array_values(array_filter($members, static fn(array $member): bool => $member['index'] === $index));
        if ($rows === []) {
            return [['attribute' => 'indexColumns', 'expected' => $expected, 'actual' => null]];
        }

        $keys = array_values(array_filter($rows, static fn(array $member): bool => !$member['included']));
        $attributes = [
            'indexColumns' => [$expected, array_column($keys, 'column')],
            'unique' => [$unique, !in_array(false, array_column($rows, 'unique'), true)],
            'included' => [false, in_array(true, array_column($rows, 'included'), true)],
            'partial' => [false, in_array(true, array_column($rows, 'partial'), true)],
            'prefixed' => [false, array_filter(array_column($rows, 'prefixLength'), static fn(?int $length): bool => $length !== null) !== []],
        ];
        if ($requireUsable) {
            $attributes['usable'] = [true, self::usable(array_column($rows, 'usable'))];
        }
        $differences = [];
        foreach ($attributes as $attribute => [$wanted, $actual]) {
            if ($wanted !== $actual) {
                $differences[] = ['attribute' => $attribute, 'expected' => $wanted, 'actual' => $actual];
            }
        }

        return $differences;
    }

    /**
     * @param list<string> $actual
     * @param array<array-key,mixed> $expected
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
     * @param array<array-key,mixed> $columns
     * @phpstan-assert list<string> $columns
     * @psalm-assert list<string> $columns
     * @throws SchemaException
     */
    public static function validateColumns(array $columns): void
    {
        if (!array_is_list($columns)) {
            throw SchemaException::invalid('Expected key columns must be an ordered list of distinct names.');
        }
        foreach ($columns as $column) {
            if (!is_string($column)) {
                throw SchemaException::invalid('Expected key column must be a string.');
            }
            Blueprint::assertUnqualifiedIdentifier($column);
        }
        if (count(array_unique($columns)) !== count($columns)) {
            throw SchemaException::invalid('Expected key columns must be an ordered list of distinct names.');
        }
    }

    /** @param list<bool|null> $flags */
    private static function usable(array $flags): ?bool
    {
        if (in_array(false, $flags, true)) {
            return false;
        }

        return in_array(null, $flags, true) ? null : true;
    }
}
