<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Schema;

use Infocyph\DBLayer\Exceptions\SchemaException;

/**
 * Bounded grammar for native CHECK deparsing, not a general SQL normalizer.
 * Identifiers, literal types and tree structure are retained.
 *
 * @internal
 */
final class NetworkCheckExpression
{
    private const string TOKEN = <<<'REGEX'
        ~\G(?:[\x09-\x0d\x20]++|N?'(?:[^'\\]++|'')*+'|"(?:[^"]++|"")*+"|\x60[A-Za-z_][A-Za-z0-9_]*\x60|\[[A-Za-z_][A-Za-z0-9_]*\]|-?[0-9]++(?:\.[0-9]++)?(?:[eE][+-]?[0-9]++)?|[A-Za-z_][A-Za-z0-9_]*+|<=|>=|<>|!=|[=<>(),])~i
        REGEX;

    private int $position = 0;

    /** @param list<string> $tokens */
    private function __construct(private readonly array $tokens, private readonly string $driver) {}

    /**
     * Return a canonical tree only for the supported native expression subset.
     *
     * @param list<string> $columns
     */
    public static function normalize(string $driver, string $expression, array $columns): ?string
    {
        if (strlen($expression) > 65536 || str_contains($expression, "\0")) {
            return null;
        }

        try {
            $parser = new self(self::tokenize($driver, $expression, $columns), $driver);
            $tree = $parser->disjunction(0);

            return $parser->peek() === null ? $tree : null;
        } catch (SchemaException) {
            return null;
        }
    }

    /** @throws SchemaException */
    private static function classify(string $driver, string $token): string
    {
        if ($token[0] === "'" || strtoupper(substr($token, 0, 2)) === "N'") {
            return self::literal($driver, $token);
        }
        if (in_array($token[0], ['"', "\x60", '['], true)) {
            return self::identifier($driver, $token);
        }
        if (preg_match('/^-?[0-9]/D', $token) === 1) {
            return 'number:' . $token;
        }
        $upper = strtoupper($token);
        if (in_array($upper, ['AND', 'OR', 'NOT', 'IN', 'IS', 'NULL', 'TRUE', 'FALSE', 'OCTET_LENGTH', 'DATALENGTH', 'JSON_VALID'], true)) {
            return $upper;
        }
        if (preg_match('/^[A-Za-z_]/D', $token) === 1) {
            return 'column:' . ($driver === 'pgsql' ? strtolower($token) : $token);
        }

        return $token === '!=' ? '<>' : $token;
    }

    /** @throws SchemaException */
    private static function identifier(string $driver, string $token): string
    {
        $quote = $token[0];
        $allowed = match ($driver) {
            'pgsql' => '"',
            'mysql', 'mariadb' => "\x60",
            'mssql' => '[',
            default => '',
        };
        if ($quote !== $allowed) {
            throw SchemaException::invalid('Unsupported CHECK identifier quoting.');
        }

        return 'column:' . str_replace($quote . $quote, $quote, substr($token, 1, -1));
    }

    /** @throws SchemaException */
    private static function literal(string $driver, string $token): string
    {
        if ($token[0] === "'") {
            return 'literal:' . $token;
        }
        if ($driver !== 'mssql') {
            throw SchemaException::invalid('Unsupported national CHECK literal.');
        }

        return 'literal:N' . substr($token, 1);
    }

    /**
     * @param list<string> $columns
     * @return list<string>
     * @throws SchemaException
     */
    private static function tokenize(string $driver, string $expression, array $columns): array
    {
        $tokens = [];
        $names = array_fill_keys($columns, true);
        for ($offset = 0, $length = strlen($expression); $offset < $length;) {
            if (preg_match(self::TOKEN, $expression, $matches, 0, $offset) !== 1) {
                throw SchemaException::invalid('Unsupported native CHECK token.');
            }
            $token = $matches[0];
            $offset += strlen($token);
            if (trim($token) === '') {
                continue;
            }
            $value = self::classify($driver, $token);
            if (str_starts_with($value, 'column:') && !isset($names[substr($value, 7)])) {
                throw SchemaException::invalid('Unknown CHECK column or unsupported keyword.');
            }
            $tokens[] = $value;
            if (count($tokens) > 2048) {
                throw SchemaException::invalid('CHECK token limit exceeded.');
            }
        }

        return $tokens;
    }

    /** @throws SchemaException */
    private function atom(int $depth): string
    {
        if ($depth > 64) {
            throw SchemaException::invalid('CHECK nesting limit exceeded.');
        }
        $token = $this->take();
        if ($token === '(') {
            $tree = $this->disjunction($depth + 1);
            $this->expect(')');

            return $tree;
        }
        if (str_starts_with($token, 'column:') || str_starts_with($token, 'number:') || str_starts_with($token, 'literal:')) {
            return $token;
        }
        if ($this->driver === 'pgsql' && in_array($token, ['TRUE', 'FALSE'], true)) {
            return 'boolean:' . $token;
        }
        $functions = match ($this->driver) {
            'mysql', 'pgsql' => ['OCTET_LENGTH'],
            'mariadb' => ['OCTET_LENGTH', 'JSON_VALID'],
            'mssql' => ['DATALENGTH'],
            default => [],
        };
        if (in_array($token, $functions, true)) {
            $this->expect('(');
            $column = $this->take();
            if (!str_starts_with($column, 'column:')) {
                throw SchemaException::invalid('CHECK function requires a direct column.');
            }
            $this->expect(')');

            return serialize([$token, $column]);
        }

        throw SchemaException::invalid('Unsupported CHECK operand.');
    }

    /** @throws SchemaException */
    private function comparison(int $depth): string
    {
        $left = $this->atom($depth);
        $operator = $this->peek();
        if (in_array($operator, ['=', '<>', '<', '<=', '>', '>='], true)) {
            $this->take();

            return serialize([$operator, $left, $this->atom($depth)]);
        }
        if ($operator === 'IS') {
            $this->take();
            $negated = $this->peek() === 'NOT';
            if ($negated) {
                $this->take();
            }
            $this->expect('NULL');

            return serialize([$negated ? 'IS NOT NULL' : 'IS NULL', $left]);
        }
        if ($operator === 'IN' || $operator === 'NOT') {
            return $this->membership($left, $operator, $depth);
        }

        return $left;
    }

    /** @throws SchemaException */
    private function conjunction(int $depth): string
    {
        $left = $this->negation($depth);
        while ($this->peek() === 'AND') {
            $this->take();
            $left = serialize(['AND', $left, $this->negation($depth)]);
        }

        return $left;
    }

    /** @throws SchemaException */
    private function disjunction(int $depth): string
    {
        $left = $this->conjunction($depth);
        while ($this->peek() === 'OR') {
            $this->take();
            $left = serialize(['OR', $left, $this->conjunction($depth)]);
        }

        return $left;
    }

    /** @throws SchemaException */
    private function expect(string $token): void
    {
        if ($this->take() !== $token) {
            throw SchemaException::invalid('Unsupported CHECK expression structure.');
        }
    }

    /** @throws SchemaException */
    private function membership(string $left, string $operator, int $depth): string
    {
        $this->take();
        if ($operator === 'NOT') {
            $this->expect('IN');
        }
        $this->expect('(');
        $values = [$this->atom($depth)];
        while ($this->peek() === ',') {
            $this->take();
            $values[] = $this->atom($depth);
        }
        $this->expect(')');

        return serialize([$operator === 'NOT' ? 'NOT IN' : 'IN', $left, $values]);
    }

    /** @throws SchemaException */
    private function negation(int $depth): string
    {
        if ($depth > 64) {
            throw SchemaException::invalid('CHECK nesting limit exceeded.');
        }
        if ($this->peek() === 'NOT') {
            $this->take();

            return serialize(['NOT', $this->negation($depth + 1)]);
        }

        return $this->comparison($depth);
    }

    private function peek(): ?string
    {
        return $this->tokens[$this->position] ?? null;
    }

    /** @throws SchemaException */
    private function take(): string
    {
        $token = $this->peek();
        if ($token === null) {
            throw SchemaException::invalid('Incomplete CHECK expression.');
        }
        $this->position++;

        return $token;
    }
}
