<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal Reuse the same relation steps for insert, replacement and deletion. */
final readonly class RelationWritePlan
{
    /**
     * @param list<array{link:RelationWriteStep, unlinkByOwner:?RelationWriteStep, unlink:?RelationWriteStep}> $links
     * @param list<LinkUpdateStep> $linkUpdates All replacement reads precede the first unlink.
     * @param list<OwnedBatchWriteStep|RelationWriteStep> $detach
     * @param array<string, RelationWriteStep> $orphanOwners By generated removal method.
     * @param array<string, OwnedBatchWriteStep|OwnedChildWriteStep> $orphanItems By generated removal method.
     * @param list<OwnedBatchWriteStep|OwnedChildWriteStep> $insertBefore
     * @param list<OwnedBatchWriteStep|OwnedChildWriteStep> $insertAfter
     * @param list<OwnedBatchWriteStep|OwnedChildWriteStep> $updateBefore
     * @param list<OwnedBatchWriteStep|OwnedChildWriteStep> $updateAfter
     * @param list<OwnedBatchWriteStep|OwnedChildWriteStep> $deleteBefore
     * @param list<OwnedBatchWriteStep|OwnedChildWriteStep> $deleteAfter
     */
    public function __construct(
        public array $links,
        public array $linkUpdates,
        public array $detach,
        public array $orphanOwners,
        public array $orphanItems,
        public array $insertBefore,
        public array $insertAfter,
        public array $updateBefore,
        public array $updateAfter,
        public array $deleteBefore,
        public array $deleteAfter,
    ) {}
}
