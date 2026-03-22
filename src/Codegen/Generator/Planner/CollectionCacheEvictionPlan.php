<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

final class CollectionCacheEvictionPlan
{
    /**
     * @param string[] $keyColumns
     * @param array<string, string> $keyProperties property => column
     * @param string[]|null $dynamicGuardFields fields to guard for GUARDED_FALLBACK
     * @param string[]|null $whereOldKeyTokens WHERE tokens for old-key recovery (DUAL_KEY)
     */
    public function __construct(
        public readonly string $relationId,
        public readonly string $region,
        public readonly array $keyColumns,
        public readonly array $keyProperties,
        public readonly EvictionStrategy $strategy,
        public readonly ?array $dynamicGuardFields = null,
        public readonly ?array $whereOldKeyTokens = null,
        public readonly ?OldKeyLookupPlan $lookupPlan = null,
        public readonly bool $snapshotAvailable = false,
    ) {}
}
