<?php
declare(strict_types=1);

namespace Archetype\Policy;

use Archetype\Codegen\Runtime\SqlLexer;
use Archetype\Codegen\Runtime\SqlLexicalRules;
use Archetype\Codegen\Runtime\SqlScan;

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
        if (self::containsSqlCommentToken($normalizedWhere)) {
            throw new \InvalidArgumentException(
                'Policy scope WHERE clause must not contain SQL comments ("--", "#" or "/*")'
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
        if (!str_contains($sql, '--') && !str_contains($sql, '/*') && !str_contains($sql, '#')) {
            return false;
        }
        // A scope is constructed without a connection and can be applied to any variant.
        foreach (SqlLexicalRules::MODES as $mode) {
            foreach (SqlLexer::scan($sql, SqlScan::Statement, $mode) as $span) {
                if ($span === SqlLexer::AMBIGUOUS || $span[0] === '/' || $span[0] === '-' || $span[0] === '#') {
                    return true;
                }
            }
        }
        return false;
    }
}
