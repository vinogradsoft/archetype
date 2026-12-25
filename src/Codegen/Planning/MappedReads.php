<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\EmbeddedColumn;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Linking\LinkedMapping;

/** @internal The paths read from an entity can differ from both its columns and its SQL bindings. */
final class MappedReads
{
    /** @var array<string, array<string, true>> */
    public array $results = [];
    /** @var array<string, array<string, true>> */
    public array $embedded = [];
    /** @var array<string, array<string, EmbeddedColumn>> Required nested reads by result map and full path. */
    public array $nested = [];

    /** @param array<string, CompiledSelect|CompiledDml> $statements */
    public function __construct(private readonly LinkedMapping $linked, MapperWritePlan $writes, array $statements)
    {
        foreach ($linked->mapper->getResultMaps() as $id => $map) {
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
            foreach ($plan->refreshSource->arguments ?? [] as $argument) {
                $this->add($map, $argument['property']);
            }
            if ($map->hasRelations()) {
                $this->relations($map, $plan->relations);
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
        $id = $map->getId();
        if (isset($this->results[$id][$path]) || isset($this->nested[$id][$path])) {
            return;
        }
        $dot = strpos($path, '.');
        if ($dot !== false) {
            $column = $this->linked->resultColumns[$id]->nested[$path] ?? null;
            if ($column === null) {
                throw new PropertyPlanException($map, substr($path, 0, $dot), "Unknown embedded path '{$path}'");
            }
            $this->nested[$id][$path] = $column;
            $this->embedded[$column->embedded->target->getId()][$column->field->getProperty()] = true;
            $path = $column->embedded->property;
        }
        $this->results[$id][$path] = true;
    }

    private function operation(ResultMapIr $map, WriteOperationPlan $write): void
    {
        foreach ($write->steps as $step) {
            if ($step->policy?->tenant !== null) {
                $this->add($map, $step->policy->tenant);
            }
            foreach ($step->policy->assignments ?? [] as $property => $_) {
                $this->add($map, $property);
            }
            foreach ($step->arguments as $argument) {
                if (is_string($argument)) {
                    $this->add($map, $argument);
                }
            }
        }
        foreach ($write->evictions as $eviction) {
            $this->crud($eviction);
        }
    }

    private function crud(CrudEvictionPlan $eviction): void
    {
        foreach ([$eviction->current, $eviction->identity, $eviction->recovery] as $key) {
            if ($key !== null) {
                $this->key($eviction->map, $key);
            }
        }
    }

    private function relations(ResultMapIr $map, RelationWritePlan $relations): void
    {
        foreach ([
            $relations->insertBefore, $relations->insertAfter,
            $relations->updateBefore, $relations->updateAfter,
            $relations->deleteBefore, $relations->deleteAfter,
            $relations->orphanOwners,
        ] as $group) {
            foreach ($group as $step) {
                if ($step instanceof CascadeGuard) {
                    continue;
                }
                if ($step instanceof LinkUpdateStep) {
                    $step = $step->operation;
                }
                if (!$step instanceof RelationWriteStep || $step->needsChild) {
                    $this->add($map, $step->relation->getProperty());
                }
                if ($step instanceof RelationWriteStep) {
                    if ($step->policy?->tenant !== null) {
                        $this->add($map, $step->policy->tenant);
                    }
                    foreach ($step->policy->childTenants ?? [] as [$child, $path]) {
                        if ($path !== null) {
                            $this->add($child, $path);
                        }
                    }
                    foreach ($step->arguments as $argument) {
                        if (is_array($argument) && $argument['property'] !== null) {
                            $this->add($argument['child'] ? $step->target->map : $map, $argument['property']);
                        }
                    }
                }
            }
        }
    }

    private function direct(DirectWritePlan $plan): void
    {
        foreach ([...$plan->owners, ...$plan->targets] as $eviction) {
            $this->crud($eviction);
        }
        foreach ($plan->relations as $eviction) {
            if ($eviction instanceof RelationEvictionPlan) {
                $this->key($eviction->map, $eviction->arguments);
                continue;
            }
            foreach ($eviction->current->paramProperties ?? [] as $path) {
                $this->add($eviction->map, $path);
            }
            foreach ($eviction->lookup->source->arguments ?? [] as $argument) {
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
