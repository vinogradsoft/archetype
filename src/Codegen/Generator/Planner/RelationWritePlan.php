<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

/** @internal Reuse the same relation steps for insert, replacement and deletion. */
final readonly class RelationWritePlan
{
    /**
     * @param list<array{link:RelationWriteStep, unlinkByOwner:?RelationWriteStep, unlink:?RelationWriteStep}> $links
     * @param list<LinkUpdateStep> $linkUpdates All replacement reads precede the first unlink.
     * @param array<string, RelationWriteStep> $detach By property.
     * @param list<RelationWriteStep> $orphanOwners
     * @param array<string, array<string, true>|null> $updateMasks By relation property. Null means invalidate the snapshot.
     */
    public function __construct(
        public array $links,
        public array $linkUpdates,
        public array $detach,
        public array $orphanOwners,
        public array $updateMasks,
    ) {}
}
