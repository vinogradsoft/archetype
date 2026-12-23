<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal Ordered graph writes. Several named clients can still share one executor at runtime. */
final readonly class WriteOperationPlan
{
    public ?string $client;
    public bool $readsCollectionSnapshot;

    /**
     * @param non-empty-list<GraphWriteStep> $steps
     * @param non-empty-list<string> $clients
     * @param list<CrudEvictionPlan> $evictions
     * @param array<string, true>|null $collectionMask
     */
    public function __construct(
        public array $steps,
        public array $clients,
        public SnapshotAction $snapshot,
        public ?SnapshotAction $partialSnapshot,
        public array $evictions,
        public ?array $collectionMask,
        public ?string $partialVersion,
        public ?GraphInsertPlan $insertState,
        public ?SingleRowUpdatePlan $singleRow,
    ) {
        $this->client = count($clients) === 1 ? $clients[0] : null;
        $this->readsCollectionSnapshot = array_any(
            $evictions, static fn(CrudEvictionPlan $plan): bool => $plan->snapshotFields !== null,
        );
    }

    /** An UPSERT owns its own invalidation and must not publish a graph snapshot. */
    public function managesState(): bool
    {
        return $this->evictions !== [] || ($this->snapshot !== SnapshotAction::NONE
            && $this->snapshot !== SnapshotAction::UNCONFIRMED);
    }
}
