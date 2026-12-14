<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Tests\Unit;

use Infocyph\DBLayer\Exceptions\SchemaException;
use Infocyph\DBLayer\Schema\SchemaCatalogValue;

it('preserves native catalog flags without equating unknown and false', function (): void {
    expect(SchemaCatalogValue::nullableFlag(['flag' => null], 'flag'))->toBeNull()
        ->and(SchemaCatalogValue::nullableFlag(['flag' => 0], 'flag'))->toBeFalse()
        ->and(SchemaCatalogValue::nullableFlag(['flag' => '0'], 'flag'))->toBeFalse()
        ->and(SchemaCatalogValue::nullableFlag(['flag' => 1], 'flag'))->toBeTrue()
        ->and(SchemaCatalogValue::nullableFlag(['flag' => '1'], 'flag'))->toBeTrue()
        ->and(fn() => SchemaCatalogValue::nullableFlag([], 'flag'))->toThrow(SchemaException::class)
        ->and(fn() => SchemaCatalogValue::nullableFlag(['flag' => 'false'], 'flag'))->toThrow(SchemaException::class)
        ->and(fn() => SchemaCatalogValue::nullableFlag(['flag' => true], 'flag'))->toThrow(SchemaException::class)
        ->and(fn() => SchemaCatalogValue::nullableFlag(['flag' => 2], 'flag'))->toThrow(SchemaException::class);
});

it('distinguishes missing and nullable native catalog strings', function (): void {
    expect(SchemaCatalogValue::nullableString(['name' => null], 'name'))->toBeNull()
        ->and(SchemaCatalogValue::nullableString(['name' => ''], 'name'))->toBe('')
        ->and(SchemaCatalogValue::nullableString(['name' => 'key_name'], 'name'))->toBe('key_name')
        ->and(fn() => SchemaCatalogValue::nullableString([], 'name'))->toThrow(SchemaException::class)
        ->and(fn() => SchemaCatalogValue::nullableString(['name' => 1], 'name'))->toThrow(SchemaException::class);
});

it('rejects malformed catalog scalar representations instead of coercing them', function (): void {
    foreach ([' 1', '1.0', '', 'true', -1, 1.0, [], new \stdClass()] as $value) {
        expect(fn(): ?bool => SchemaCatalogValue::nullableFlag(['flag' => $value], 'flag'))->toThrow(SchemaException::class);
    }
    foreach ([false, 1.0, [], new \stdClass()] as $value) {
        expect(fn(): ?string => SchemaCatalogValue::nullableString(['name' => $value], 'name'))->toThrow(SchemaException::class);
    }
});
