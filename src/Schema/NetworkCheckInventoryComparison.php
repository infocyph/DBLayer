<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

/**
 * Match the compiler's complete network CHECK inventory without executing expressions.
 *
 * @internal
 * @phpstan-type Check array{name:?string,expression:string}
 * @psalm-type Check = array{name:?string,expression:string}
 * @phpstan-type NativeCheck array{name:?string,expression:string,enabled:?bool,validated:?bool,supported:?bool}
 * @psalm-type NativeCheck = array{name:?string,expression:string,enabled:?bool,validated:?bool,supported:?bool}
 * @phpstan-type Difference array{attribute:string,name:?string,reason:'mismatch'|'unsupported',expected:string|bool|null,actual:string|bool|null}
 * @psalm-type Difference = array{attribute:string,name:?string,reason:'mismatch'|'unsupported',expected:string|bool|null,actual:string|bool|null}
 * @phpstan-type Result array{status:'equivalent'|'mismatch'|'unsupported',differences:list<Difference>}
 * @psalm-type Result = array{status:'equivalent'|'mismatch'|'unsupported',differences:list<Difference>}
 */
final class NetworkCheckInventoryComparison
{
    /**
     * @param list<Check> $expected
     * @param list<NativeCheck> $actual
     * @param list<string> $expectedColumns
     * @param list<string> $actualColumns
     * @return Result
     */
    public static function compare(string $driver, array $expected, array $actual, array $expectedColumns, array $actualColumns): array
    {
        $names = array_column($actual, 'name');
        if (in_array(null, $names, true) || count(array_unique($names, SORT_REGULAR)) !== count($names)) {
            return self::result([self::difference('catalogIdentity', null, 'unsupported', 'unique native CHECK names', 'missing or duplicate name')]);
        }
        $differences = [];
        foreach (array_diff($expectedColumns, $actualColumns) as $column) {
            $differences[] = self::difference('columnBinding', null, 'mismatch', $column, null);
        }
        $remaining = $actual;
        $implicit = array_values(array_filter($expected, static fn(array $check): bool => $check['name'] === null));
        $named = array_values(array_filter($expected, static fn(array $check): bool => $check['name'] !== null));
        array_push($differences, ...self::compareNamed($driver, $named, $remaining, $actualColumns));
        [$implicitDifferences, $unresolved] = self::compareImplicit($driver, $implicit, $remaining, $actualColumns);
        array_push($differences, ...$implicitDifferences);
        foreach ($remaining as $row) {
            $differences[] = self::difference('unexpected', $row['name'], $unresolved ? 'unsupported' : 'mismatch', null, $row['expression']);
        }

        return self::result($differences);
    }

    /**
     * @phpstan-param Check $expected
     * @psalm-param Check $expected
     * @phpstan-param NativeCheck $actual
     * @psalm-param NativeCheck $actual
     * @param list<string> $columns
     * @return list<Difference>
     */
    private static function compareCheck(string $driver, array $expected, array $actual, array $columns): array
    {
        $name = $actual['name'];
        $differences = [];
        $wanted = NetworkCheckExpression::normalize($driver, $expected['expression'], $columns);
        $observed = NetworkCheckExpression::normalize($driver, $actual['expression'], $columns);
        if ($actual['supported'] !== true || $wanted === null || $observed === null) {
            $differences[] = self::difference('expression', $name, 'unsupported', $expected['expression'], $actual['expression']);
        } elseif ($wanted !== $observed) {
            $differences[] = self::difference('expression', $name, 'mismatch', $expected['expression'], $actual['expression']);
        }
        $flags = ['enabled' => $actual['enabled']];
        if (in_array($driver, ['pgsql', 'mssql'], true)) {
            $flags['validated'] = $actual['validated'];
        }
        foreach ($flags as $attribute => $flag) {
            if ($flag !== true) {
                $differences[] = self::difference($attribute, $name, $flag === null ? 'unsupported' : 'mismatch', true, $flag);
            }
        }

        return $differences;
    }

    /**
     * @param list<Check> $expected
     * @param array<int,NativeCheck> $remaining
     * @param list<string> $actualColumns
     * @return array{list<Difference>,bool}
     */
    private static function compareImplicit(string $driver, array $expected, array &$remaining, array $actualColumns): array
    {
        $differences = [];
        $unresolved = false;
        foreach ($expected as $check) {
            [$matches, $unknown] = self::implicitMatches($driver, $check['expression'], $remaining, $actualColumns);
            if (count($matches) !== 1) {
                $unresolved = $unresolved || $unknown || $matches !== [];
                $differences[] = self::difference('implicitCheck', null, $unknown || $matches !== [] ? 'unsupported' : 'mismatch', $check['expression'], null);

                continue;
            }
            $key = array_key_first($matches);
            $row = $matches[$key];
            unset($remaining[$key]);
            array_push($differences, ...self::compareCheck($driver, $check, $row, $actualColumns));
        }

        return [$differences, $unresolved];
    }

    /**
     * @param list<Check> $expected
     * @param array<int,NativeCheck> $remaining
     * @param list<string> $actualColumns
     * @return list<Difference>
     */
    private static function compareNamed(string $driver, array $expected, array &$remaining, array $actualColumns): array
    {
        $differences = [];
        foreach ($expected as $check) {
            $matches = array_filter($remaining, static fn(array $row): bool => $row['name'] === $check['name']);
            if (count($matches) !== 1) {
                $differences[] = self::difference('catalogIdentity', $check['name'], $matches === [] ? 'mismatch' : 'unsupported', $check['expression'], $matches === [] ? null : 'duplicate name');
                $remaining = array_diff_key($remaining, $matches);

                continue;
            }
            $key = array_key_first($matches);
            $row = $matches[$key];
            unset($remaining[$key]);
            array_push($differences, ...self::compareCheck($driver, $check, $row, $actualColumns));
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
     * @param array<int,NativeCheck> $remaining
     * @param list<string> $actualColumns
     * @return array{array<int,NativeCheck>,bool}
     */
    private static function implicitMatches(string $driver, string $expression, array $remaining, array $actualColumns): array
    {
        $tree = NetworkCheckExpression::normalize($driver, $expression, $actualColumns);
        $matches = [];
        $unknown = $tree === null;
        foreach ($remaining as $key => $row) {
            $observed = NetworkCheckExpression::normalize($driver, $row['expression'], $actualColumns);
            if ($observed === null || $row['supported'] !== true) {
                $unknown = true;
            } elseif ($tree !== null && $tree === $observed) {
                $matches[$key] = $row;
            }
        }

        return [$matches, $unknown];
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
