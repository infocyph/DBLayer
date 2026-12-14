<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

/**
 * Exact SQLite CHECK inventory comparison. Never evaluates SQL expressions.
 *
 * @internal
 * @phpstan-type Check array{name:?string,expression:string}
 * @psalm-type Check = array{name:?string,expression:string}
 * @phpstan-type Difference array{attribute:string,name:?string,reason:'mismatch'|'unsupported',expected:string|bool|null,actual:string|bool|null}
 * @psalm-type Difference = array{attribute:string,name:?string,reason:'mismatch'|'unsupported',expected:string|bool|null,actual:string|bool|null}
 * @phpstan-type Result array{status:'equivalent'|'mismatch'|'unsupported',differences:list<Difference>}
 * @psalm-type Result = array{status:'equivalent'|'mismatch'|'unsupported',differences:list<Difference>}
 */
final class SQLiteCheckInventoryComparison
{
    /**
     * @param list<Check> $expected
     * @param list<Check> $actual
     * @param list<string> $expectedColumns
     * @param list<string> $actualColumns
     * @return Result
     */
    public static function compare(array $expected, array $actual, ?bool $enabled, array $expectedColumns, array $actualColumns): array
    {
        $wanted = self::group($expected);
        $observed = self::group($actual);
        $differences = [];
        foreach (array_unique([...array_keys($wanted), ...array_keys($observed)]) as $key) {
            array_push($differences, ...self::compareGroup($wanted[$key] ?? [], $observed[$key] ?? []));
        }
        foreach (array_diff($expectedColumns, $actualColumns) as $column) {
            $differences[] = self::difference('columnBinding', null, 'mismatch', $column, null);
        }
        if (($expected !== [] || $actual !== []) && $enabled !== true) {
            $differences[] = self::difference('checkConstraints', null, $enabled === null ? 'unsupported' : 'mismatch', true, $enabled);
        }
        $status = $differences === [] ? 'equivalent' : 'unsupported';
        foreach ($differences as $difference) {
            if ($difference['reason'] === 'mismatch') {
                $status = 'mismatch';

                break;
            }
        }

        return ['status' => $status, 'differences' => $differences];
    }

    /** @return Result */
    public static function unsupported(string $attribute, string $expected, string $actual): array
    {
        return ['status' => 'unsupported', 'differences' => [self::difference($attribute, null, 'unsupported', $expected, $actual)]];
    }

    /**
     * @param list<Check> $expected
     * @param list<Check> $actual
     * @return list<Difference>
     */
    private static function compareGroup(array $expected, array $actual): array
    {
        $first = $expected[0] ?? $actual[0] ?? null;
        if ($first === null) {
            return [];
        }
        $name = $first['name'];
        if ($name !== null && (count($expected) > 1 || count($actual) > 1)) {
            return [self::difference('catalogIdentity', $name, 'unsupported', 'one named CHECK', 'duplicate name')];
        }
        $differences = [];
        if ($name !== null && $expected !== [] && $actual !== []) {
            if ($expected[0]['name'] !== $actual[0]['name']) {
                $differences[] = self::difference('name', $name, 'mismatch', $expected[0]['name'], $actual[0]['name']);
            }
            if ($expected[0]['expression'] !== $actual[0]['expression']) {
                $differences[] = self::difference('expression', $name, 'mismatch', $expected[0]['expression'], $actual[0]['expression']);
            }

            return $differences;
        }
        $matched = min(count($expected), count($actual));
        foreach (array_slice($expected, $matched) as $check) {
            $differences[] = self::difference('missing', $check['name'], 'mismatch', $check['expression'], null);
        }
        foreach (array_slice($actual, $matched) as $check) {
            $differences[] = self::difference('unexpected', $check['name'], 'mismatch', null, $check['expression']);
        }

        return $differences;
    }

    /**
     * @phpstan-param 'mismatch'|'unsupported' $reason
     * @psalm-param 'mismatch'|'unsupported' $reason
     * @return Difference
     */
    private static function difference(string $attribute, ?string $name, string $reason, string|bool|null $expected, string|bool|null $actual): array
    {
        return ['attribute' => $attribute, 'name' => $name, 'reason' => $reason, 'expected' => $expected, 'actual' => $actual];
    }

    /**
     * @param list<Check> $checks
     * @return array<string,list<Check>>
     */
    private static function group(array $checks): array
    {
        $groups = [];
        foreach ($checks as $check) {
            $key = $check['name'] === null ? 'expression:' . $check['expression'] : 'name:' . strtolower($check['name']);
            $groups[$key][] = $check;
        }

        return $groups;
    }
}
