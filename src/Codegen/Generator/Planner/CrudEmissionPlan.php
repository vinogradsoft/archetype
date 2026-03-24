<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

final class CrudEmissionPlan
{
    /**
     * @param string[]|null $guardFields
     */
    public function __construct(
        public readonly CrudEmissionPath $path,
        public readonly CurrentKeyMode $currentKeyMode,
        public readonly ?array $guardFields = null,
    ) {}
}
