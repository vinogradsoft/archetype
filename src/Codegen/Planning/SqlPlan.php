<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Sql\SqlDialect;

/** @internal Fixed targets and portable queries have exactly one variant. */
final readonly class SqlPlan
{
    /**
     * @param array<string, string> $keys Mapper input path => SQL key.
     * @param array<string, SqlVariant> $alternatives Only different variants, by lexical rules.
     * @param array<string, string> $lockOverrides Only different locks, by database dialect.
     */
    public function __construct(
        public array $keys,
        public SqlVariant $primary,
        public array $alternatives = [],
        public ?self $selectKey = null,
        public ?string $lock = null,
        public array $lockOverrides = [],
        // Use the client syntax for provider predicates, raw substitutions and conditional executable comments.
        public bool $useClientSyntax = false,
        // The fixed part of the query already rules out a portable fallback.
        public bool $requiresClientDialect = false,
        // Only the assembled statement can prove that late SQL keeps the same quote boundaries.
        public bool $checkMySqlPolicyQuotes = false,
    ) {}

    public function forDialect(?SqlDialect $dialect): SqlVariant
    {
        if ($dialect === null || $this->alternatives === []) {
            return $this->primary;
        }
        return $this->alternatives[$dialect->lexerMode()] ?? $this->primary;
    }

    public function lockFor(?SqlDialect $dialect): ?string
    {
        if ($dialect === null || $this->lockOverrides === []) {
            return $this->lock;
        }
        return $this->lockOverrides[$dialect->value] ?? $this->lock;
    }
}
