<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Linking\LinkedMapping;

/** @internal Only selected methods can require a new object or refill an existing one. */
final class HydrationTargets
{
    /** @var array<string, true> */
    public array $build = [];
    /** @var array<string, true> */
    public array $hydrateExisting = [];
    /** @var array<string, true> */
    public array $embedded = [];

    /**
     * @param array<string, CompiledSelect|CompiledDml> $statements
     * @param array<string, LazyRelationPlan> $lazy
     */
    public function __construct(private readonly LinkedMapping $linked, array $statements, array $lazy)
    {
        foreach ($statements as $statement) {
            $map = $statement->map;
            if ($map === null) {
                continue;
            }
            if ($statement instanceof CompiledDml) {
                $assign = $statement->result === DmlResult::Assign;
                $this->record($map, !$assign, $assign);
                continue;
            }
            // Even an unlocked read can complete a partial object obtained from another mapper.
            $relations = $statement->relations;
            if ($relations === null) {
                $this->record($map, true, $statement->tracksIdentity);
                continue;
            }
            foreach ([$relations->root, ...$relations->joined] as $node) {
                $this->record($node->resultMap, true, $node->idColumns !== []);
            }
        }
        foreach ($lazy as $loader) {
            // A lazy association fills the existing proxy. A collection calls its SELECT.
            if ($loader->reset === null) {
                $this->record($loader->target, false, true);
            }
        }
    }

    private function record(ResultMapIr $map, bool $build, bool $hydrateExisting): void
    {
        $id = $map->getId();
        if ((!$build || isset($this->build[$id])) && (!$hydrateExisting || isset($this->hydrateExisting[$id]))) {
            return;
        }
        $discriminator = $this->linked->discriminators[$id] ?? null;
        if ($discriminator !== null) {
            foreach ($discriminator->targets as $target) {
                $this->record($target, $build, $hydrateExisting);
            }
            if (!$discriminator->useBase) {
                return;
            }
        }
        if ($build) {
            $this->build[$id] = true;
        }
        if ($hydrateExisting) {
            $this->hydrateExisting[$id] = true;
        }
        foreach ($this->linked->resultColumns[$id]->embedded as $ref) {
            $this->embedded[$ref->target->getId()] = true;
        }
    }
}
