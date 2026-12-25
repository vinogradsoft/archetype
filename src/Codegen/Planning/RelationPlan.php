<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

final readonly class RelationPlan
{
    /**
     * @param list<RelationNode> $joined
     * @param list<RelationSelect> $selects
     * @param list<RelationNode> $deferred Keyed paths published after a successful cursor read.
     * @param array<int, list<int>> $peerIds Other nodes to consult before the shared map, by node ID.
     * @param array<string, int> $depths Recursive relation key to counter number in this mapper.
     */
    public function __construct(
        public RelationNode $root,
        public array $joined,
        public array $selects,
        public array $deferred,
        public array $peerIds,
        public bool $refreshManaged,
        private string $rootClient,
        public array $depths = [],
    ) {}

    /** A secondary read can observe a different transaction than its parent. */
    public function secondaryClient(RelationLoad $relation): ?string
    {
        $client = $relation->client;
        return $client === $this->rootClient ? null : $client;
    }

    public function usesCursor(): bool
    {
        return $this->deferred !== [];
    }
}
