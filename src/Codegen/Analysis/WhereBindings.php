<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Sql\SqlLexer;

/** @internal Recognize only equalities that actually constrain the target row. */
final class WhereBindings
{
    /**
     * @param list<string> $tokens
     * @return array<string, list<string>>
     */
    public static function resolve(array $tokens, ?string $target): array
    {
        // These constructs have their own logical operators and precedence.
        if (array_intersect($tokens, ['CASE', 'BETWEEN', 'XOR', '|', '&']) !== []) {
            return [];
        }
        return self::expression($tokens, $target, 0);
    }

    /**
     * @param list<string> $tokens
     * @return array<string, list<string>>
     */
    private static function expression(array $tokens, ?string $target, int $level): array
    {
        if ($tokens === [] || $level > 32) {
            return [];
        }
        $depth = 0;
        $wrapped = $tokens[0] === '(';
        $last = array_key_last($tokens);
        $or = $and = [];
        foreach ($tokens as $i => $token) {
            if ($token === '(' || $token === '[') {
                $depth++;
            } elseif ($token === ')' || $token === ']') {
                // "(a AND b) = (0)" has two groups, not one outer pair.
                if (--$depth === 0 && $i !== $last) {
                    $wrapped = false;
                }
            } elseif ($depth === 0 && $token === 'OR') {
                $or[] = $i;
            } elseif ($depth === 0 && $token === 'AND') {
                $and[] = $i;
            }
        }
        if ($or !== [] || $and !== []) {
            $offset = 0;
            $result = null;
            $ends = $or !== [] ? $or : $and;
            $ends[] = count($tokens);
            foreach ($ends as $end) {
                $branch = self::expression(array_slice($tokens, $offset, $end - $offset), $target, $level + 1);
                $offset = $end + 1;
                if ($result === null) {
                    $result = $branch;
                } elseif ($or === []) {
                    $result += $branch;
                } else {
                    // OR can prove a key only if every branch constrains that column.
                    $result = array_intersect_key($result, $branch);
                    foreach ($result as $column => $names) {
                        $result[$column] = array_values(array_unique([...$names, ...$branch[$column]]));
                    }
                }
            }
            return $result;
        }

        if ($wrapped && $tokens[$last] === ')') {
            return self::expression(array_slice($tokens, 1, -1), $target, $level + 1);
        }
        if (count($tokens) === 5 && $tokens[1] === '.' && $target !== null
            && SqlLexer::identifier($tokens[0]) === $target) {
            $tokens = array_slice($tokens, 2);
        }
        if (count($tokens) !== 3 || $tokens[1] !== '=' || !str_starts_with($tokens[2], ':') || strlen($tokens[2]) === 1) {
            return [];
        }
        $column = SqlLexer::identifier($tokens[0]);
        return $column === null ? [] : [$column => [substr($tokens[2], 1)]];
    }
}
