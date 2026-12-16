<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Ir\StatementIr;

/** @internal */
final readonly class UpdateFieldPlan
{
    /**
     * @param list<StatementIr> $statements
     * @param array<string, string> $properties Snapshot key to mapped property path.
     * @param array<string, array<string, true>> $masks Conditional SET keys per statement ID.
     * @param array<string, true> $allowlist Fields that may trigger a write.
     */
    public function __construct(
        public array $statements,
        public array $properties,
        public array $masks,
        public array $allowlist,
        public ?StatementIr $optimistic,
        public ?string $fullOnlyStatement,
    ) {}
}
