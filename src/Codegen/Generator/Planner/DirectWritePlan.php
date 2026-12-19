<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

/** @internal Cache effects of direct DML, indexed by statement ID in emission order. */
final readonly class DirectWritePlan
{
    /**
     * @param array<string, list<CrudEvictionPlan>> $owners
     * @param array<string, list<RelationEvictionPlan|BatchEvictionPlan>> $relations
     * @param array<string, list<CrudEvictionPlan>> $targets
     */
    public function __construct(
        public array $owners,
        public array $relations,
        public array $targets,
    ) {}
}
