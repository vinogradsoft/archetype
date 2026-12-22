<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal Collection cache effects of one direct write, in emission order. */
final readonly class DirectWritePlan
{
    /**
     * @param list<CrudEvictionPlan> $owners
     * @param list<RelationEvictionPlan|BatchEvictionPlan> $relations
     * @param list<CrudEvictionPlan> $targets
     */
    public function __construct(
        public array $owners,
        public array $relations,
        public array $targets,
    ) {}

    public function isEmpty(): bool
    {
        return $this->owners === [] && $this->relations === [] && $this->targets === [];
    }
}
