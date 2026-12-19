<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

final readonly class CrudEmissionPlan
{
    /**
     * @param array<string, list<string>> $maskFields Field mask names for each collection key component.
     */
    public function __construct(
        public CrudEmissionPath $path,
        public CurrentKeyMode $currentKeyMode,
        public array $maskFields = [],
    ) {}

    public function removesChangedSnapshot(): bool
    {
        return $this->path->usesSnapshot() && $this->currentKeyMode !== CurrentKeyMode::STABLE;
    }
}
