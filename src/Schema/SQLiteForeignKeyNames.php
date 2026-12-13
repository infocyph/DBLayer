<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

/**
 * Correlate explicit declarations to native FK groups only when unambiguous.
 *
 * @internal
 * @phpstan-import-type ForeignMember from SchemaForeignKeyCatalog
 * @psalm-import-type ForeignMember from SchemaForeignKeyCatalog
 * @phpstan-import-type Declaration from SQLiteForeignKeyDeclarations
 * @psalm-import-type Declaration from SQLiteForeignKeyDeclarations
 */
final class SQLiteForeignKeyNames
{
    /**
     * @param list<ForeignMember> $members
     * @param list<Declaration> $declarations
     * @return list<ForeignMember>
     */
    public static function correlate(array $members, array $declarations): array
    {
        $groups = [];
        foreach ($members as $member) {
            $groups[$member['id']][] = $member;
        }
        $candidates = [];
        $uses = [];
        foreach ($groups as $id => $group) {
            foreach ($declarations as $index => $declaration) {
                if (self::matches($group, $declaration)) {
                    $candidates[$id][] = $index;
                    $uses[$index] = ($uses[$index] ?? 0) + 1;
                }
            }
        }

        foreach ($members as &$member) {
            $matches = $candidates[$member['id']] ?? [];
            if (count($matches) === 1 && $uses[$matches[0]] === 1) {
                $member['name'] = $declarations[$matches[0]]['name'];
            }
        }
        unset($member);

        return $members;
    }

    /**
     * @param non-empty-list<ForeignMember> $group
     * @param array{name:?string,columns:list<string>,referencedTable:string,referencedColumns:list<string>} $declaration
     */
    private static function matches(array $group, array $declaration): bool
    {
        if (strtolower($group[0]['referencedTable']) !== strtolower($declaration['referencedTable'])
            || array_map(strtolower(...), array_column($group, 'column')) !== array_map(strtolower(...), $declaration['columns'])) {
            return false;
        }
        if ($declaration['referencedColumns'] === []) {
            return true;
        }
        $native = array_map(static fn(?string $name): ?string => $name === null ? null : strtolower($name), array_column($group, 'referencedColumn'));

        return $native === array_map(strtolower(...), $declaration['referencedColumns']);
    }
}
