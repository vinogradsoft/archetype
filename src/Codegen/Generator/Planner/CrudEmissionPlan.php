<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

final class CrudEmissionPlan
{
    /**
     * @param array<string, list<string>> $maskFields Field mask names for each collection key component.
     */
    public function __construct(
        public readonly CrudEmissionPath $path,
        public readonly CurrentKeyMode $currentKeyMode,
        public readonly array $maskFields = [],
    ) {}
}
