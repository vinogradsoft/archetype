<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\PrimaryKeyLookup;

/**
 * @internal A collection entry stores ordered IDs. Only its declared primary key
 * select or a cached target can supply the rows for those IDs.
 * @phpstan-type CollectionConfig array{
 *     usage:string, region:string, client:string, idColumns:string[], paramOrder:string[], targetType?:string, required?:array<string,true>
 * }
 */
final readonly class CollectionCacheReadPlan
{
    /** @var array<string, CollectionConfig> */
    public array $config;
    /** @var array<string, PrimaryKeyLookup> */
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
                $config[$id]['required'] = array_fill_keys($relation['targetColumns'], true);
                ++$cached;
            }
            if ($relation['targetLookup']?->client === $relation['client']) {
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
