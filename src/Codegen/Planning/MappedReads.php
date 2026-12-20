<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\WriteGraph;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;

/** @internal The paths read from an entity can differ from both its columns and its SQL bindings. */
final class MappedReads
{
    /** @var array<string, array<string, true>> */
    public array $results = [];
    /** @var array<string, array<string, true>> */
    public array $embedded = [];

    /** @param array<string, CompiledSelect|CompiledDml> $statements */
    public function __construct(MapperIr $mapper, MapperWritePlan $writes, array $statements)
    {
        foreach ($mapper->getResultMaps() as $id => $map) {
            $plan = $writes->operations[$id];
            if (!$writes->graph->enabled) {
                // Without a write graph the snapshot contains every field, including the ID.
                $this->results[$id] = array_fill_keys($plan->fields->properties, true);
                continue;
            }
            foreach ([...$map->getIdProperties(), ...$plan->fields->properties] as $path) {
                $this->add($map, $path);
            }
            foreach ([$plan->insert, $plan->update, $plan->delete] as $write) {
                if ($write !== null) {
                    $this->operation($map, $write);
                }
            }
            foreach ($plan->refresh->paramPropertyMap ?? [] as $argument) {
                $this->add($map, $argument['property']);
            }
            if ($map->hasRelations()) {
                $this->relations($map, $plan, $writes->graph);
            }
        }
        foreach ($statements as $statement) {
            if ($statement instanceof CompiledDml && !$statement->direct->isEmpty()) {
                $this->direct($statement->direct);
            }
        }
    }

    private function add(ResultMapIr $map, string $path): void
    {
        if (str_contains($path, '.')) {
            $parts = explode('.', $path, 2);
            $ref = $map->findEmbeddable($parts[0])
                ?? throw new \LogicException("Missing embeddable for '{$path}' in '{$map->getId()}'");
            $this->embedded[$ref->getMapId()][$parts[1]] = true;
            $path = $parts[0];
        }
        $this->results[$map->getId()][$path] = true;
    }

    private function operation(ResultMapIr $map, WriteOperationPlan $write): void
    {
        foreach ($write->steps as $step) {
            foreach ($step->arguments as $argument) {
                if (is_string($argument)) {
                    $this->add($map, $argument);
                }
            }
        }
        foreach ($write->evictions as $eviction) {
            foreach ([...array_values($eviction->currentProperties), ...array_values($eviction->whereProperties)] as $path) {
                $this->add($map, $path);
            }
            foreach ($eviction->lookup->lookupArgs ?? [] as $argument) {
                $this->add($map, $argument['property']);
            }
        }
    }

    private function relations(ResultMapIr $map, MapWritePlan $plan, WriteGraph $graph): void
    {
        $id = $map->getId();
        $owned = $graph->owned[$id];
        $children = [...$owned['update_before'], ...$owned['update_after']];
        if ($plan->insert !== null) {
            array_push($children, ...$owned['insert_before'], ...$owned['insert_after']);
        }
        if ($plan->delete !== null) {
            array_push($children, ...$owned['delete_before'], ...$owned['delete_after']);
            foreach ($owned['detach'] as $relation) {
                if ($relation->getDetachBatchId() !== null) {
                    $children[] = $relation;
                }
            }
        }
        foreach ($children as $child) {
            $this->add($map, $child->getProperty());
        }
        $relations = $plan->relations;
        $steps = [...$relations->detach, ...$relations->orphanOwners];
        foreach ($relations->links as $link) {
            foreach ($link as $step) {
                if ($step !== null) {
                    $steps[] = $step;
                }
            }
        }
        foreach ($steps as $step) {
            if ($step->needsChild) {
                $this->add($map, $step->relation->getProperty());
            }
            foreach ($step->arguments as $argument) {
                if ($argument['property'] !== null) {
                    $this->add($argument['child'] ? $step->target : $map, $argument['property']);
                }
            }
        }
    }

    private function direct(DirectWritePlan $plan): void
    {
        foreach ([...$plan->owners, ...$plan->targets] as $eviction) {
            foreach ([$eviction->current, $eviction->identity, $eviction->recovery] as $key) {
                if ($key !== null) {
                    $this->key($eviction->map, $key);
                }
            }
        }
        foreach ($plan->relations as $eviction) {
            if ($eviction instanceof RelationEvictionPlan) {
                $this->key($eviction->map, $eviction->arguments);
                continue;
            }
            foreach ($eviction->current->paramProperties ?? [] as $path) {
                $this->add($eviction->map, $path);
            }
            foreach ($eviction->lookup->lookupArgs ?? [] as $argument) {
                $this->add($eviction->map, $argument['property']);
            }
        }
    }

    private function key(ResultMapIr $map, StatementKeyPlan $key): void
    {
        foreach ($key->paramSources as $source) {
            if ($source['sourceKind'] === KeySourceKind::RESULT_MAP_OBJECT_READ) {
                $this->add($map, $source['property']);
            }
        }
    }
}
