<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Exceptions\SchemaException;

/** @internal */
final class SchemaForeignKeyComparison
{
    /**
     * @param list<array{id:string,name:?string,ordinal:int,column:string,referencedNamespace:string,referencedTable:string,referencedColumn:?string,onUpdate:string,onDelete:string,enabled:?bool,validated:?bool}> $members
     * @param array<array-key,mixed> $expected
     * @return list<array{attribute:string,expected:list<string|bool>,actual:list<string|bool|null>|null}>
     * @throws SchemaException
     */
    public static function compare(array $members, array $expected): array
    {
        self::validate($expected);
        $groups = [];
        foreach ($members as $member) {
            $groups[$member['id']][] = $member;
        }
        $matches = array_values(array_filter($groups, static fn(array $group): bool => array_column($group, 'column') === $expected['columns']));
        if ($matches === []) {
            return [['attribute' => 'columns', 'expected' => array_values($expected['columns']), 'actual' => null]];
        }
        if (count($matches) > 1 && isset($expected['name'])) {
            $matches = array_values(array_filter(
                $matches,
                static fn(array $group): bool => array_column($group, 'name') === array_fill(0, count($group), $expected['name']),
            ));
        }
        if (count($matches) !== 1) {
            throw SchemaException::invalid('Ambiguous foreign keys for expected ordered local columns.');
        }
        $rows = $matches[0];
        $attributes = [
            'referencedColumn' => array_values($expected['referencedColumns']),
        ];
        foreach (['referencedNamespace', 'referencedTable', 'onUpdate', 'onDelete', 'name', 'enabled', 'validated'] as $attribute) {
            if (isset($expected[$attribute])) {
                $attributes[$attribute] = array_fill(0, count($rows), $expected[$attribute]);
            }
        }
        $differences = [];
        foreach ($attributes as $attribute => $wanted) {
            $actual = array_map(static fn(array $row): string|bool|null => $row[$attribute], $rows);
            if ($actual !== $wanted) {
                $differences[] = ['attribute' => $attribute, 'expected' => $wanted, 'actual' => $actual];
            }
        }

        return $differences;
    }

    /**
     * @param array<array-key,mixed> $expected
     * @phpstan-assert array{columns:array<array-key,string>,referencedColumns:array<array-key,string>,referencedNamespace:string,referencedTable:string,onUpdate:string,onDelete:string,name?:string,enabled?:bool,validated?:bool} $expected
     * @psalm-assert array{columns:array<array-key,string>,referencedColumns:array<array-key,string>,referencedNamespace:string,referencedTable:string,onUpdate:string,onDelete:string,name?:string,enabled?:bool,validated?:bool} $expected
     * @throws SchemaException
     */
    private static function validate(array $expected): void
    {
        self::validateShape($expected);
        SchemaKeyComparison::validateColumns($expected['columns']);
        SchemaKeyComparison::validateColumns($expected['referencedColumns']);
        if ($expected['columns'] === [] || count($expected['columns']) !== count($expected['referencedColumns'])) {
            throw SchemaException::invalid('Foreign key expectation requires equal nonempty column pairs.');
        }
        Blueprint::assertUnqualifiedIdentifier($expected['referencedNamespace']);
        Blueprint::assertUnqualifiedIdentifier($expected['referencedTable']);
        if (isset($expected['name'])) {
            Blueprint::assertUnqualifiedIdentifier($expected['name']);
        }
        foreach ([$expected['onUpdate'], $expected['onDelete']] as $action) {
            if (!in_array($action, ['NO ACTION', 'RESTRICT', 'CASCADE', 'SET NULL', 'SET DEFAULT'], true)) {
                throw SchemaException::invalid('Invalid expected native foreign key action.');
            }
        }
    }

    /**
     * @param array<array-key,mixed> $expected
     * @phpstan-assert array{columns:array<array-key,mixed>,referencedColumns:array<array-key,mixed>,referencedNamespace:string,referencedTable:string,onUpdate:string,onDelete:string,name?:string,enabled?:bool,validated?:bool} $expected
     * @psalm-assert array{columns:array<array-key,mixed>,referencedColumns:array<array-key,mixed>,referencedNamespace:string,referencedTable:string,onUpdate:string,onDelete:string,name?:string,enabled?:bool,validated?:bool} $expected
     * @throws SchemaException
     */
    private static function validateShape(array $expected): void
    {
        $required = [
            'columns' => 'array',
            'referencedColumns' => 'array',
            'referencedNamespace' => 'string',
            'referencedTable' => 'string',
            'onUpdate' => 'string',
            'onDelete' => 'string',
        ];
        $allowed = $required + ['name' => 'string', 'enabled' => 'boolean', 'validated' => 'boolean'];
        if (array_diff_key($required, $expected) !== []) {
            throw SchemaException::invalid('Foreign key comparison is missing required expectations.');
        }
        foreach (array_keys($expected) as $attribute) {
            if (($allowed[$attribute] ?? null) !== gettype($expected[$attribute])) {
                throw SchemaException::invalid('Unknown or incorrectly typed foreign key expectation: ' . $attribute);
            }
        }
    }
}
