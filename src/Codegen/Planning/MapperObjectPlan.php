<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\Discriminator;
use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\ResultMapIr;

/** @internal Construction, refresh and snapshot access share the same property descriptions. */
final readonly class MapperObjectPlan
{
    /**
     * @param array<string, HydrationPlan<ResultMapIr>> $results
     * @param array<string, HydrationPlan<EmbeddableMapIr>> $embedded
     * @param array<string, Discriminator> $discriminators
     * @param array<string, true> $untrackedRefresh Maps that can refresh properties outside their snapshots.
     */
    public function __construct(
        public array $results,
        public array $embedded,
        public array $discriminators,
        public array $untrackedRefresh,
    ) {}

    /** @return list<string> Slots a constructor or setter may have initialized on any concrete target. */
    public function initialProperties(ResultMapIr $map): array
    {
        $properties = $this->results[$map->getId()]->initialProperties;
        foreach ($this->discriminators[$map->getId()]->targets ?? [] as $target) {
            $properties = array_merge($properties, $this->results[$target->getId()]->initialProperties);
        }
        return array_values(array_unique($properties));
    }

    public function path(ResultMapIr $map, string $path): MappedPath
    {
        return $this->results[$map->getId()]->paths[$path]
            ?? throw new \LogicException("Unplanned property read '{$map->getId()}.{$path}'");
    }
}
