<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Driver\SQLServer;

use Infocyph\DBLayer\Exceptions\QueryException;
use PDO;

/** Safely inline bindings for SQL Server's direct-query-only SHOWPLAN mode. */
final class SQLServerBindingInterpolator
{
    /**
     * @param array<int|string,mixed> $bindings
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    public static function interpolate(PDO $pdo, string $sql, array $bindings): string
    {
        $values = self::quotedBindings($pdo, $bindings);
        $result = '';
        $position = 0;
        $usedNames = [];
        $length = strlen($sql);

        for ($index = 0; $index < $length;) {
            $char = $sql[$index];

            if (in_array($char, ["'", '"', '['], true)) {
                $result .= self::consumeQuoted($sql, $index, $char);

                continue;
            }

            if (substr($sql, $index, 2) === '--') {
                $result .= self::consumeLineComment($sql, $index);

                continue;
            }

            if (substr($sql, $index, 2) === '/*') {
                $result .= self::consumeBlockComment($sql, $index);

                continue;
            }

            if ($char === '?') {
                $result .= self::positionalValue($sql, $values, $position);
                $position++;
                $index++;

                continue;
            }

            if ($char === ':' && preg_match('/\G:([A-Za-z_][A-Za-z0-9_]*)/', $sql, $match, 0, $index) === 1) {
                $result .= self::namedValue($match[1], $values, $usedNames);
                $index += strlen($match[0]);

                continue;
            }

            $result .= $char;
            $index++;
        }

        self::assertAllPositionalBindingsUsed($sql, $values, $position);
        self::assertAllNamedBindingsUsed($values, $usedNames);

        return $result;
    }

    /**
     * @param array{positional:list<string>,named:array<string,string>} $values
     * @param array<string,true> $usedNames
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    private static function assertAllNamedBindingsUsed(array $values, array $usedNames): void
    {
        $unused = array_diff_key($values['named'], $usedNames);

        if ($unused !== []) {
            throw QueryException::invalidParameter('bindings', 'Unused named SQL Server execution-plan bindings: ' . implode(', ', array_keys($unused)) . '.');
        }
    }

    /**
     * @param array{positional:list<string>,named:array<string,string>} $values
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    private static function assertAllPositionalBindingsUsed(string $sql, array $values, int $position): void
    {
        $expected = count($values['positional']);

        if ($position !== $expected) {
            throw QueryException::bindingCountMismatch($sql, $position, $expected);
        }
    }

    private static function consumeBlockComment(string $sql, int &$index): string
    {
        $start = $index;
        $depth = 1;
        $length = strlen($sql);
        $index += 2;

        while ($index < $length && $depth > 0) {
            $token = substr($sql, $index, 2);
            $depth += match ($token) {
                '/*' => 1,
                '*/' => -1,
                default => 0,
            };
            $index += in_array($token, ['/*', '*/'], true) ? 2 : 1;
        }

        return substr($sql, $start, $index - $start);
    }

    private static function consumeLineComment(string $sql, int &$index): string
    {
        $end = strpos($sql, "\n", $index + 2);
        $end = $end === false ? strlen($sql) : $end + 1;
        $value = substr($sql, $index, $end - $index);
        $index = $end;

        return $value;
    }

    private static function consumeQuoted(string $sql, int &$index, string $opening): string
    {
        $closing = $opening === '[' ? ']' : $opening;
        $start = $index++;
        $length = strlen($sql);

        while ($index < $length) {
            if ($sql[$index] !== $closing) {
                $index++;

                continue;
            }

            $index++;
            if ($index < $length && $sql[$index] === $closing) {
                $index++;

                continue;
            }

            break;
        }

        return substr($sql, $start, $index - $start);
    }

    private static function isQuotedLiteral(string $quoted): bool
    {
        if (str_contains($quoted, "\0")) {
            return false;
        }

        return preg_match("/\\A(?:N)?'(?:[^']|'')*'\\z/D", $quoted) === 1;
    }

    /**
     * @param array{positional:list<string>,named:array<string,string>} $values
     * @param array<string,true> $usedNames
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    private static function namedValue(string $name, array $values, array &$usedNames): string
    {
        if (!array_key_exists($name, $values['named'])) {
            throw QueryException::invalidParameter('bindings', "Missing named binding [{$name}] for SQL Server execution plan.");
        }

        $usedNames[$name] = true;

        return $values['named'][$name];
    }

    /**
     * @param array{positional:list<string>,named:array<string,string>} $values
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    private static function positionalValue(string $sql, array $values, int $position): string
    {
        if (!array_key_exists($position, $values['positional'])) {
            throw QueryException::bindingCountMismatch($sql, $position + 1, count($values['positional']));
        }

        return $values['positional'][$position];
    }

    /**
     * Only scalar SQL tokens or a verified quoted SQL Server string literal.
     * @psalm-taint-escape sql
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    private static function quote(PDO $pdo, mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value) && is_finite($value)) {
            return (string) $value;
        }
        if (!is_string($value)) {
            throw QueryException::invalidParameter('bindings', 'SQL Server execution-plan bindings must be scalar or null.');
        }

        $quoted = $pdo->quote($value, PDO::PARAM_STR);
        if (!is_string($quoted) || !self::isQuotedLiteral($quoted)) {
            throw QueryException::invalidParameter('bindings', 'SQL Server could not quote an execution-plan binding as one literal.');
        }

        return $quoted;
    }

    /**
     * @param array<int|string,mixed> $bindings
     * @return array{positional:list<string>,named:array<string,string>}
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    private static function quotedBindings(PDO $pdo, array $bindings): array
    {
        $positional = [];
        $named = [];

        foreach ($bindings as $key => $value) {
            $quoted = self::quote($pdo, $value);

            if (is_int($key)) {
                $positional[] = $quoted;

                continue;
            }

            $name = self::validatedBindingName($key);
            if (isset($named[$name])) {
                throw QueryException::invalidParameter('bindings', 'Duplicate normalized SQL Server binding name.');
            }

            $named[$name] = $quoted;
        }

        return ['positional' => $positional, 'named' => $named];
    }

    /**
     * Names are lookup keys, never SQL fragments.
     * @psalm-taint-escape sql
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     */
    private static function validatedBindingName(string $key): string
    {
        $name = ltrim($key, ':');
        if (preg_match('/\\A[A-Za-z_][A-Za-z0-9_]*\\z/D', $name) !== 1) {
            throw QueryException::invalidParameter('bindings', 'Invalid SQL Server binding name.');
        }

        return $name;
    }
}
