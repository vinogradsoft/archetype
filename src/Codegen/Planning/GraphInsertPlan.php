<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal The first insert establishes the identity used by all subsequent graph statements. */
final readonly class GraphInsertPlan
{
    /**
     * @param array<string, string> $snapshotPatch Snapshot fields assigned by the first insert.
     * @param list<string>|null $assignedProperties Properties assigned by the chain, or null for a returned row.
     */
    public function __construct(
        public ?string $generatedProperty,
        public ?InsertKeyPlan $capture,
        public bool $readIdentityAfter,
        public bool $snapshotAfter,
        public array $snapshotPatch,
        public ?array $assignedProperties,
    ) {}
}
