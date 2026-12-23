<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal Effects of one statement, including calls from a write graph. */
final readonly class DirectWritePlan
{
    public bool $hasUpsertEffects;
    public bool $needsBindings;

    /**
     * @param list<CrudEvictionPlan> $owners
     * @param list<RelationEvictionPlan|BatchEvictionPlan> $relations
     * @param list<CrudEvictionPlan> $targets
     * @param array<string, list<string>|null> $entityKeys Identity type to SQL bindings, null evicts the type.
     * @param array<string, array<string, string>|null> $collectionKeys Relation to loader argument bindings, null evicts its region.
     */
    public function __construct(
        public array $owners = [],
        public array $relations = [],
        public array $targets = [],
        public array $entityKeys = [],
        public array $collectionKeys = [],
    ) {
        $this->hasUpsertEffects = $entityKeys !== [] || $collectionKeys !== [];
        $this->needsBindings = $this->hasUpsertEffects && (
            array_any($entityKeys, static fn(?array $key): bool => $key !== null)
            || array_any($collectionKeys, static fn(?array $key): bool => $key !== null)
        );
    }

    public function isEmpty(): bool
    {
        return $this->owners === [] && $this->relations === [] && $this->targets === [] && !$this->hasUpsertEffects;
    }
}
