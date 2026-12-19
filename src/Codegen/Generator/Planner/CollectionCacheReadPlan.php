<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

/**
 * @internal A collection entry stores ordered IDs. Only its declared primary key
 * select or a cached target can supply the rows for those IDs.
 * @phpstan-import-type ResultMapLookup from CollectionCachePlan
 * @phpstan-type CollectionConfig array{
 *     usage:string, region:string, client:string, idColumns:string[], paramOrder:string[], targetType?:string
 * }
 */
final readonly class CollectionCacheReadPlan
{
    /** @var array<string, CollectionConfig> */
    public array $config;
    /** @var array<string, ResultMapLookup> */
    public array $lookups;
    public bool $hasCachedTargets;
    public bool $allTargetsCached;

    /** @param list<string> $cachedTypes */
    public function __construct(CollectionCachePlan $collections, array $cachedTypes)
    {
        $types = array_fill_keys($cachedTypes, true);
        $config = $lookups = [];
        $cached = 0;
        foreach ($collections->relations as $id => $relation) {
            $config[$id] = [
                'usage' => $relation['usage'],
                'region' => $relation['region'],
                'client' => $relation['client'],
                'idColumns' => $relation['idColumns'],
                'paramOrder' => $relation['paramOrder'],
            ];
            if (isset($types[$relation['targetType']])) {
                $config[$id]['targetType'] = $relation['targetType'];
                ++$cached;
            }
            if ($relation['targetLookup'] !== null) {
                $lookups[$id] = $relation['targetLookup'];
            }
        }
        $this->config = $config;
        $this->lookups = $lookups;
        $this->hasCachedTargets = $cached > 0;
        $this->allTargetsCached = $cached > 0 && $cached === count($config);
    }

    public function canHydrate(): bool
    {
        return $this->hasCachedTargets || $this->lookups !== [];
    }
}
