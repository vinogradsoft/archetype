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
        // Use the client syntax for raw substitutions and conditional executable comments.
        public bool $useClientSyntax = false,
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
