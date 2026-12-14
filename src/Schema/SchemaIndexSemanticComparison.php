<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

/**
 * Compare the simple, ascending, full-column key declaration supported by Blueprint.
 *
 * @internal
 * @phpstan-import-type SemanticMember from SchemaIndexCatalog
 * @psalm-import-type SemanticMember from SchemaIndexCatalog
 * @phpstan-type EvidenceValue bool|int|string|list<string|null>|null
 * @psalm-type EvidenceValue = bool|int|string|list<string|null>|null
 * @phpstan-type Difference array{attribute:string,ordinal:?int,reason:'mismatch'|'unsupported',expected:EvidenceValue,actual:EvidenceValue}
 * @psalm-type Difference = array{attribute:string,ordinal:?int,reason:'mismatch'|'unsupported',expected:EvidenceValue,actual:EvidenceValue}
 * @phpstan-type Result array{status:'equivalent'|'mismatch'|'unsupported',differences:list<Difference>}
 * @psalm-type Result = array{status:'equivalent'|'mismatch'|'unsupported',differences:list<Difference>}
 */
final class SchemaIndexSemanticComparison
{
    /**
     * @param list<SemanticMember> $members
     * @param non-empty-list<string> $expected
     * @return Result
     */
    public static function index(string $driver, array $members, string $index, array $expected, bool $unique): array
    {
        $rows = array_values(array_filter($members, static fn(array $member): bool => $member['index'] === $index));

        return self::compare($driver, $rows, $expected, $unique, false);
    }

    /**
     * @param array{columns:list<string>,implicitRowid:bool,members:list<SemanticMember>} $primary
     * @param non-empty-list<string> $expected
     * @return Result
     */
    public static function primary(string $driver, array $primary, array $expected): array
    {
        if ($primary['columns'] !== $expected) {
            return self::result([self::difference('columns', null, 'mismatch', $expected, $primary['columns'])]);
        }
        if ($driver === 'sqlite' && $primary['implicitRowid'] && $primary['members'] === [] && count($expected) === 1) {
            return self::result([]);
        }

        return self::compare($driver, $primary['members'], $expected, true, true);
    }

    /**
     * @param list<SemanticMember> $rows
     * @param non-empty-list<string> $expected
     * @return Result
     */
    private static function compare(string $driver, array $rows, array $expected, bool $unique, bool $primary): array
    {
        if ($rows === []) {
            return self::result([self::difference('columns', null, 'mismatch', $expected, null)]);
        }
        $keys = array_values(array_filter($rows, static fn(array $member): bool => !$member['included']));
        if (self::isAmbiguous($rows, $keys)) {
            return self::result([self::difference('catalogIdentity', null, 'unsupported', 'one ordered index', null)]);
        }
        $actual = array_column($keys, 'column');
        $differences = [];
        if ($expected !== $actual) {
            $differences[] = self::difference('columns', null, 'mismatch', $expected, $actual);
        }
        foreach ($rows as $row) {
            array_push($differences, ...self::member($driver, $row, $unique, $primary));
        }

        return self::result($differences);
    }

    /**
     * @param EvidenceValue $expected
     * @param EvidenceValue $actual
     * @phpstan-param 'mismatch'|'unsupported' $reason
     * @psalm-param 'mismatch'|'unsupported' $reason
     * @return Difference
     */
    private static function difference(string $attribute, ?int $ordinal, string $reason, bool|int|string|array|null $expected, bool|int|string|array|null $actual): array
    {
        return ['attribute' => $attribute, 'ordinal' => $ordinal, 'reason' => $reason, 'expected' => $expected, 'actual' => $actual];
    }

    /**
     * @param list<SemanticMember> $rows
     * @param list<SemanticMember> $keys
     */
    private static function isAmbiguous(array $rows, array $keys): bool
    {
        if ($keys === [] || count(array_unique(array_column($rows, 'index'))) !== 1
            || count(array_unique(array_column($rows, 'unique'), SORT_REGULAR)) !== 1
            || count(array_unique(array_column($rows, 'primary'), SORT_REGULAR)) !== 1) {
            return true;
        }

        return array_column($keys, 'ordinal') !== range(1, count($keys));
    }

    /**
     * @phpstan-param SemanticMember $row
     * @psalm-param SemanticMember $row
     * @return list<Difference>
     */
    private static function member(string $driver, array $row, bool $unique, bool $primary): array
    {
        $ordinal = $row['ordinal'];
        if ($row['included']) {
            return [self::difference('included', $ordinal, 'mismatch', false, true)];
        }
        $attributes = [
            'unique' => [$unique, $row['unique']],
            'primary' => [$primary, $row['primary']],
            'partial' => [false, $row['partial']],
            'descending' => [false, $row['descending']],
            'collationMatchesColumn' => [true, $row['collationMatchesColumn']],
        ];
        if ($primary) {
            $attributes['columnNotNull'] = [true, $row['columnNotNull']];
        }
        if ($unique) {
            $attributes['nullsNotDistinct'] = [$driver === 'mssql', $row['nullsNotDistinct']];
        }
        $differences = self::required($attributes + self::nativeAttributes($driver, $row, $unique, $primary), $ordinal);
        if ($row['prefixLength'] !== null) {
            $differences[] = self::difference('prefixLength', $ordinal, 'mismatch', null, $row['prefixLength']);
        }
        if (in_array($driver, ['mysql', 'mariadb'], true) && $row['storageEngine'] !== 'InnoDB') {
            $differences[] = self::difference('storageEngine', $ordinal, 'unsupported', 'InnoDB', $row['storageEngine']);
        }

        return $differences;
    }

    /**
     * @phpstan-param SemanticMember $row
     * @psalm-param SemanticMember $row
     * @return array<string,array{bool|string,bool|string|null}>
     */
    private static function nativeAttributes(string $driver, array $row, bool $unique, bool $primary): array
    {
        return match ($driver) {
            'sqlite' => [
                'method' => ['btree', $row['method']],
                'origin' => [$primary ? 'pk' : 'c', $row['origin']],
            ],
            'mysql', 'mariadb' => [
                'method' => ['BTREE', $row['method']],
                'visible' => [true, $row['visible']],
            ] + ($unique ? ['uniqueChecks' => [true, $row['uniqueChecks']]] : []),
            'pgsql' => [
                'method' => ['btree', $row['method']],
                'usable' => [true, $row['usable']],
                'nullsFirst' => [false, $row['nullsFirst']],
                'defaultOperatorClass' => [true, $row['defaultOperatorClass']],
                'operatorClassNamespace' => ['pg_catalog', $row['operatorClassNamespace']],
                'operatorClassMatchesColumnType' => [true, $row['operatorClassMatchesColumnType']],
                'exclusion' => [false, $row['exclusion']],
            ] + ($unique ? ['immediate' => [true, $row['immediate']]] : []),
            'mssql' => [
                'rowstore' => [true, $row['method'] === null ? null : in_array($row['method'], ['CLUSTERED', 'NONCLUSTERED'], true)],
                'usable' => [true, $row['usable']],
            ] + ($unique ? ['ignoreDuplicateKey' => [false, $row['ignoreDuplicateKey']]] : []),
            default => ['supportedDriver' => [true, null]],
        };
    }

    /**
     * @param array<string,array{bool|string,bool|string|null}> $attributes
     * @return list<Difference>
     */
    private static function required(array $attributes, int $ordinal): array
    {
        $differences = [];
        foreach ($attributes as $attribute => [$expected, $actual]) {
            if ($expected !== $actual) {
                $differences[] = self::difference($attribute, $ordinal, $actual === null ? 'unsupported' : 'mismatch', $expected, $actual);
            }
        }

        return $differences;
    }

    /**
     * @param list<Difference> $differences
     * @return Result
     */
    private static function result(array $differences): array
    {
        $status = $differences === [] ? 'equivalent' : 'unsupported';
        foreach ($differences as $difference) {
            if ($difference['reason'] === 'mismatch') {
                $status = 'mismatch';

                break;
            }
        }

        return ['status' => $status, 'differences' => $differences];
    }
}
