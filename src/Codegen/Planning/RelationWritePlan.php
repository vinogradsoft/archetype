<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/**
 * @internal Ordered operations on either side of the owner's own statements.
 * @phpstan-type Step OwnedBatchWriteStep|OwnedChildWriteStep|RelationWriteStep|LinkUpdateStep|CascadeGuard
 */
final readonly class RelationWritePlan
{
    /**
     * @param list<Step> $insertBefore
     * @param list<Step> $insertAfter
     * @param list<Step> $updateBefore
     * @param list<Step> $updateAfter
     * @param list<Step> $deleteBefore
     * @param list<Step> $deleteAfter
     * @param array<string, RelationWriteStep> $orphanOwners By generated removal method.
     * @param array<string, OwnedBatchWriteStep|OwnedChildWriteStep> $orphanItems By generated removal method.
     */
    public function __construct(
        public array $insertBefore,
        public array $insertAfter,
        public array $updateBefore,
        public array $updateAfter,
        public array $deleteBefore,
        public array $deleteAfter,
        public array $orphanOwners,
        public array $orphanItems,
    ) {}
}
