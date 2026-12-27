<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\PrimaryKeyLookup;

/**
 * @internal A collection entry stores ordered IDs. Only its declared primary key
 * select or a cached target can supply the rows for those IDs.
 * @phpstan-import-type EntityConfig from MapperCachePlan
 * @phpstan-type CollectionConfig array{
 *     usage:string, region:string, client:string, idColumns:string[], paramOrder:string[],
 *     paramTypes:array<string,'int'|'string'|'bool'|'float'>, targetType?:string, targetSource?:string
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

    /** @param array<string, EntityConfig> $entities */
    public function __construct(CollectionCachePlan $collections, array $entities)
    {
        $config = $lookups = [];
        $cached = 0;
        foreach ($collections->relations as $id => $relation) {
            $config[$id] = [
                'usage' => $relation['usage'],
                'region' => $relation['region'],
                'client' => $relation['client'],
                'idColumns' => $relation['idColumns'],
                'paramOrder' => $relation['paramOrder'],
                'paramTypes' => $relation['paramTypes'],
            ];
            if (isset($entities[$relation['targetType']]['projections'][$relation['targetSource']])) {
                $config[$id]['targetType'] = $relation['targetType'];
                $config[$id]['targetSource'] = $relation['targetSource'];
                ++$cached;
            }
            if ($relation['targetLookup']?->statementId === $relation['targetSource']) {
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
