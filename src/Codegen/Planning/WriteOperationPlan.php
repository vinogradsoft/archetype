<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal Ordered graph writes for one operation. Null client means no common transaction. */
final readonly class WriteOperationPlan
{
    public bool $readsCollectionSnapshot;

    /**
     * @param non-empty-list<GraphWriteStep> $steps
     * @param list<CrudEvictionPlan> $evictions
     * @param array<string, true>|null $collectionMask
     */
    public function __construct(
        public array $steps,
        public ?string $client,
        public SnapshotAction $snapshot,
        public ?SnapshotAction $partialSnapshot,
        public array $evictions,
        public ?array $collectionMask,
        public ?string $partialVersion,
        public ?GraphInsertPlan $insertState,
        public ?SingleRowUpdatePlan $singleRow,
    ) {
        $this->readsCollectionSnapshot = array_any(
            $evictions, static fn(CrudEvictionPlan $plan): bool => $plan->snapshotFields !== null,
        );
    }
}
