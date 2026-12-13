<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Exceptions\SchemaException;

/** @internal */
final class SchemaCheckComparison
{
    /**
     * @param list<array{name:?string,expression:string,enabled:?bool,validated:?bool}> $checks
     * @param array{expression:string,enabled?:bool,validated?:bool} $expected
     * @return list<array{attribute:string,expected:string|bool,actual:string|bool|null}>
     * @throws SchemaException
     */
    public static function compare(array $checks, string $name, array $expected): array
    {
        if (str_contains($name, "\0")) {
            throw SchemaException::invalid('Invalid CHECK name.');
        }
        if (trim($expected['expression']) === '') {
            throw SchemaException::invalid('Expected native CHECK expression cannot be empty.');
        }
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
}
