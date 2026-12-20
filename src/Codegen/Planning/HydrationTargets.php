<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;

/** @internal Only selected methods can require a new object or refill an existing one. */
final class HydrationTargets
{
    /** @var array<string, true> */
    public array $build = [];
    /** @var array<string, true> */
    public array $refresh = [];
    /** @var array<string, true> */
    public array $embedded = [];

    /**
     * @param array<string, CompiledSelect|CompiledDml> $statements
     * @param array<string, LazyRelationPlan> $lazy
     */
    public function __construct(MapperIr $mapper, array $statements, array $lazy)
    {
        foreach ($statements as $statement) {
            $map = $statement->map;
            if ($map === null) {
                continue;
            }
            if ($statement instanceof CompiledDml) {
                $assign = $statement->result === DmlResult::Assign;
                $this->record($mapper, $map, !$assign, $assign);
                continue;
            }
            $relations = $statement->relations;
            if ($relations === null) {
                $this->record($mapper, $map, true, $statement->tracksIdentity && $statement->sql->lock !== null);
                continue;
            }
            foreach ([$relations->root, ...$relations->joined] as $node) {
                $this->record($mapper, $node->resultMap, true, $relations->refreshManaged && $node->idColumns !== []);
            }
        }
        foreach ($lazy as $loader) {
            // A lazy association fills the existing proxy. A collection calls its SELECT.
            if ($loader->reset === null) {
                $this->record($mapper, $loader->target, false, true);
            }
        }
    }

    private function record(MapperIr $mapper, ResultMapIr $map, bool $build, bool $refresh): void
    {
        $id = $map->getId();
        if ((!$build || isset($this->build[$id])) && (!$refresh || isset($this->refresh[$id]))) {
            return;
        }
        if ($map->hasDiscriminator()) {
            foreach (array_unique($map->getDiscriminatorCases()) as $case) {
                $this->record($mapper, $mapper->getResultMap($case), $build, $refresh);
            }
            if ($map->getDiscriminatorDefault() !== ResultMapIr::DISCRIMINATOR_DEFAULT_BASE) {
                return;
            }
        }
        if ($build) {
            $this->build[$id] = true;
        }
        if ($refresh) {
            $this->refresh[$id] = true;
        }
        foreach ($map->getEmbeddables() as $ref) {
            $this->embedded[$ref->getMapId()] = true;
        }
    }
}
