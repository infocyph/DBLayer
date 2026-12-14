<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Exceptions\SchemaException;

/**
 * Shared strict scalar boundary for native catalog descriptors.
 *
 * @internal
 */
final class SchemaCatalogValue
{
    /**
     * @param array<string,mixed> $row
     * @throws SchemaException
     */
    public static function nullableFlag(array $row, string $key): ?bool
    {
        if (!array_key_exists($key, $row)) {
            throw SchemaException::invalid('Missing native catalog flag: ' . $key);
        }

        return match ($row[$key]) {
            null => null,
            0, '0' => false,
            1, '1' => true,
            default => throw SchemaException::invalid('Invalid native catalog flag: ' . $key),
        };
    }

    /**
     * @param array<string,mixed> $row
     * @throws SchemaException
     */
    public static function nullableInteger(array $row, string $key): ?int
    {
        if (!array_key_exists($key, $row)) {
            throw SchemaException::invalid('Missing native catalog integer: ' . $key);
        }
        $value = $row[$key];
        if ($value === null) {
            return null;
        }
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value) || preg_match('/^-?(?:0|[1-9][0-9]*)$/D', $value) !== 1) {
            throw SchemaException::invalid('Invalid native catalog integer: ' . $key);
        }
        $integer = filter_var($value, FILTER_VALIDATE_INT);
        if ($integer === false) {
            throw SchemaException::invalid('Native catalog integer out of range: ' . $key);
        }

        return $integer;
    }

    /**
     * @param array<string,mixed> $row
     * @throws SchemaException
     */
    public static function nullableString(array $row, string $key): ?string
    {
        if (!array_key_exists($key, $row) || ($row[$key] !== null && !is_string($row[$key]))) {
            throw SchemaException::invalid('Invalid native catalog string: ' . $key);
        }

        return $row[$key];
    }
}
