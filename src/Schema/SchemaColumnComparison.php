<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Exceptions\SchemaException;

/**
 * Compare requested native column attributes without inferring unavailable metadata.
 *
 * @internal
 * @phpstan-type Difference array{column:string,attribute:string,reason:'missing'|'unknown'|'mismatch',expected:string|int|bool,actual:string|int|bool|null}
 * @psalm-type Difference = array{column:string,attribute:string,reason:'missing'|'unknown'|'mismatch',expected:string|int|bool,actual:string|int|bool|null}
 */
final class SchemaColumnComparison
{
    private const array ATTRIBUTES = [
        'ordinal' => 'integer',
        'nativeType' => 'string',
        'declaredNotNull' => 'boolean',
        'nativeDefault' => 'string',
        'collation' => 'string',
        'nativeIdentity' => 'boolean',
        'sqliteAutoincrement' => 'boolean',
        'generated' => 'boolean',
        'generatedExpression' => 'string',
        'characterMaximumLength' => 'integer',
        'characterOctetLength' => 'integer',
        'numericPrecision' => 'integer',
        'numericScale' => 'integer',
    ];

    /**
     * @param list<array<string,string|int|bool|null>> $actual
     * @param array<array-key,mixed> $expected
     * @return list<Difference>
     * @throws SchemaException
     */
    public static function compare(array $actual, array $expected): array
    {
        self::validate($expected);
        $byName = [];
        foreach ($actual as $column) {
            $name = $column['name'] ?? null;
            if (!is_string($name) || isset($byName[$name])) {
                throw SchemaException::invalid('Incomplete or duplicate column identity in catalog.');
            }
            $byName[$name] = $column;
        }
        $differences = [];
        ksort($expected, SORT_STRING);
        foreach ($expected as $name => $attributes) {
            ksort($attributes, SORT_STRING);
            foreach ($attributes as $attribute => $value) {
                $difference = self::difference($name, $attribute, $value, $byName[$name] ?? null);
                if ($difference !== null) {
                    $differences[] = $difference;
                }
            }
        }

        return $differences;
    }

    /**
     * @param array<string,string|int|bool|null>|null $actual
     * @return Difference|null
     */
    private static function difference(string $column, string $attribute, string|int|bool $expected, ?array $actual): ?array
    {
        $value = $actual[$attribute] ?? null;
        if ($value === $expected) {
            return null;
        }

        return [
            'column' => $column,
            'attribute' => $attribute,
            'reason' => $actual === null ? 'missing' : ($value === null ? 'unknown' : 'mismatch'),
            'expected' => $expected,
            'actual' => $value,
        ];
    }

    /**
     * @param array<array-key,mixed> $expected
     * @phpstan-assert array<string,array<string,string|int|bool>> $expected
     * @psalm-assert array<string,array<string,string|int|bool>> $expected
     * @throws SchemaException
     */
    private static function validate(array $expected): void
    {
        if ($expected === []) {
            throw SchemaException::invalid('Column comparison requires explicit expectations.');
        }
        foreach ($expected as $name => $attributes) {
            if (!is_string($name) || !is_array($attributes)) {
                throw SchemaException::invalid('Column expectation requires a column name and attribute array.');
            }
            Blueprint::assertUnqualifiedIdentifier($name);
            if ($attributes === []) {
                throw SchemaException::invalid('Column comparison requires at least one attribute per column.');
            }
            foreach (array_keys($attributes) as $attribute) {
                if ((self::ATTRIBUTES[$attribute] ?? null) !== gettype($attributes[$attribute])) {
                    throw SchemaException::invalid('Unknown or incorrectly typed column expectation: ' . $attribute);
                }
            }
        }
    }
}
