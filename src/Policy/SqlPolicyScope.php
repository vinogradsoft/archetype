<?php
declare(strict_types=1);

namespace Archetype\Policy;

final class SqlPolicyScope
{
    private string $whereClause;

    /** @var array<string, mixed> */
    private array $bindings;

    /**
     * @param array<string, mixed> $bindings
     */
    public function __construct(
        string $whereClause = '',
        array $bindings = []
    ) {
        $normalizedWhere = trim($whereClause);
        if (str_contains($normalizedWhere, ';')) {
            throw new \InvalidArgumentException('Policy scope WHERE clause must not contain ";"');
        }
        // Defense-in-depth: policy WHERE is appended into a larger statement; do not allow SQL comment tokens
        // that can rewrite/disable ORDER/LIMIT tails.
        if (self::containsSqlCommentToken($normalizedWhere)) {
            throw new \InvalidArgumentException(
                'Policy scope WHERE clause must not contain SQL comments ("--" or "/*")'
            );
        }
        $this->whereClause = $normalizedWhere;

        $normalizedBindings = [];
        foreach ($bindings as $key => $value) {
            $normalizedKey = self::normalizeBindingKey($key);
            if (array_key_exists($normalizedKey, $normalizedBindings)) {
                throw new \InvalidArgumentException("Policy scope binding key '{$normalizedKey}' collides after normalization");
            }
            $normalizedBindings[$normalizedKey] = $value;
        }
        $this->bindings = $normalizedBindings;
    }

    public static function none(): self
    {
        return new self();
    }

    public function getWhereClause(): string
    {
        return $this->whereClause;
    }

    /**
     * @return array<string, mixed>
     */
    public function getBindings(): array
    {
        return $this->bindings;
    }

    private static function normalizeBindingKey(int|string $key): string
    {
        if (!is_string($key) || $key === '') {
            throw new \InvalidArgumentException('Policy scope binding key must be a non-empty string');
        }
        $normalizedKey = $key[0] === ':' ? substr($key, 1) : $key;
        if ($normalizedKey === '') {
            throw new \InvalidArgumentException('Policy scope binding key must not be ":"');
        }
        return $normalizedKey;
    }

    private static function containsSqlCommentToken(string $sql): bool
    {
        $len = strlen($sql);
        if ($len < 2) {
            return false;
        }

        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            if ($inSingle) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $i++;
                        continue;
                    }
                    $inSingle = false;
                }
                continue;
            }

            if ($inDouble) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === '"') {
                    if ($i + 1 < $len && $sql[$i + 1] === '"') {
                        $i++;
                        continue;
                    }
                    $inDouble = false;
                }
                continue;
            }

            if ($inBacktick) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === '`') {
                    if ($i + 1 < $len && $sql[$i + 1] === '`') {
                        $i++;
                        continue;
                    }
                    $inBacktick = false;
                }
                continue;
            }

            if ($ch === "'") {
                $inSingle = true;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                continue;
            }
            if ($ch === '`') {
                $inBacktick = true;
                continue;
            }

            if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
                // Treat as line comment only when followed by whitespace or end-of-string.
                $next = $i + 2 < $len ? $sql[$i + 2] : '';
                if ($next === '' || ctype_space($next)) {
                    return true;
                }
            }
            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                return true;
            }
        }

        return false;
    }
}
