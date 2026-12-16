<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

final readonly class RelationPlan
{
    /**
     * @param list<RelationNode> $joined
     * @param list<RelationSelect> $selects
     * @param list<RelationNode> $deferred Keyed paths published after a successful cursor read.
     * @param array<int, list<string>> $peerIndexes Other indexes to consult before the shared map, by node ID.
     */
    public function __construct(
        public RelationNode $root,
        public array $joined,
        public array $selects,
        public array $deferred,
        public array $peerIndexes,
        public bool $refreshManaged,
        private string $rootClient,
    ) {}

    /** A secondary read can observe a different transaction than its parent. */
    public function secondaryClient(RelationSelect $relation): ?string
    {
        $client = ($relation->batchSelect ?? $relation->select)->getClient();
        return $client === $this->rootClient ? null : $client;
    }

    public function usesCursor(): bool
    {
        return $this->deferred !== [];
    }
}
