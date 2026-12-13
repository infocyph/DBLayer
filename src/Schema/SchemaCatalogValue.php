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
    public static function nullableString(array $row, string $key): ?string
    {
        if (!array_key_exists($key, $row) || ($row[$key] !== null && !is_string($row[$key]))) {
            throw SchemaException::invalid('Invalid native catalog string: ' . $key);
        }

        return $row[$key];
    }
}
