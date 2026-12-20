<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal */
final readonly class UpdateFieldPlan
{
    /**
     * @param array<string, string> $properties Snapshot key to mapped property path.
     * @param array<string, array<string, true>> $masks Conditional SET keys per statement ID.
     * @param array<string, true> $allowlist Fields that may trigger a write.
     */
    public function __construct(
        public array $properties,
        public array $masks,
        public array $allowlist,
        public ?string $optimisticVersion,
        public ?string $fullOnlyStatement,
    ) {}
}
