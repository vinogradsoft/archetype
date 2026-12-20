<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\Discriminator;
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
     * @param array<string, Discriminator> $discriminators
     * @param array<string, CompiledSelect|CompiledDml> $statements
     * @param array<string, LazyRelationPlan> $lazy
     */
    public function __construct(private readonly array $discriminators, array $statements, array $lazy)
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
            $relations = $statement->relations;
            if ($relations === null) {
                $this->record($map, true, $statement->tracksIdentity && $statement->sql->lock !== null);
                continue;
            }
            foreach ([$relations->root, ...$relations->joined] as $node) {
                $this->record($node->resultMap, true, $relations->refreshManaged && $node->idColumns !== []);
            }
        }
        foreach ($lazy as $loader) {
            // A lazy association fills the existing proxy. A collection calls its SELECT.
            if ($loader->reset === null) {
                $this->record($loader->target, false, true);
            }
        }
    }

    private function record(ResultMapIr $map, bool $build, bool $refresh): void
    {
        $id = $map->getId();
        if ((!$build || isset($this->build[$id])) && (!$refresh || isset($this->refresh[$id]))) {
            return;
        }
        $discriminator = $this->discriminators[$id] ?? null;
        if ($discriminator !== null) {
            foreach ($discriminator->targets as $target) {
                $this->record($target, $build, $refresh);
            }
            if (!$discriminator->useBase) {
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
