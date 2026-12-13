<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Exceptions\SchemaException;

/** @internal */
final class SchemaCheckComparison
{
    /**
     * @param list<array{name:?string,expression:string,enabled:?bool,validated:?bool}> $checks
     * @param array<array-key,mixed> $expected
     * @return list<array{attribute:string,expected:string|bool,actual:string|bool|null}>
     * @throws SchemaException
     */
    public static function compare(array $checks, string $name, array $expected): array
    {
        if (str_contains($name, "\0")) {
            throw SchemaException::invalid('Invalid CHECK name.');
        }
        self::validate($expected);
        $matches = array_values(array_filter($checks, static fn(array $check): bool => $check['name'] === $name));
        if ($matches === []) {
            return [['attribute' => 'expression', 'expected' => $expected['expression'], 'actual' => null]];
        }
        if (count($matches) !== 1) {
            throw SchemaException::invalid('Ambiguous native CHECK name.');
        }
        $actual = $matches[0];
        $differences = [];
        foreach ($expected as $attribute => $value) {
            if ($actual[$attribute] !== $value) {
                $differences[] = ['attribute' => $attribute, 'expected' => $value, 'actual' => $actual[$attribute]];
            }
        }

        return $differences;
    }

    /**
     * @param array<array-key,mixed> $expected
     * @phpstan-assert array{expression:string,enabled?:bool,validated?:bool} $expected
     * @psalm-assert array{expression:string,enabled?:bool,validated?:bool} $expected
     * @throws SchemaException
     */
    private static function validate(array $expected): void
    {
        $expression = $expected['expression'] ?? null;
        if (!is_string($expression) || trim($expression) === '') {
            throw SchemaException::invalid('Expected native CHECK expression must be a nonempty string.');
        }
        foreach ($expected as $attribute => $value) {
            if ($attribute === 'expression') {
                continue;
            }
            if (!in_array($attribute, ['enabled', 'validated'], true) || !is_bool($value)) {
                throw SchemaException::invalid('Unknown or incorrectly typed CHECK expectation: ' . $attribute);
            }
        }
    }
}
