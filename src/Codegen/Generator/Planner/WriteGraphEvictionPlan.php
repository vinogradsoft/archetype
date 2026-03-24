<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

final class WriteGraphEvictionPlan
{
    /**
     * @param string[]|null $guardFields field names for guard expression when currentKeyMode is GUARDED
     */
    public function __construct(
        public readonly WriteGraphEmissionPath $path,
        public readonly CurrentKeyMode $currentKeyMode,
        public readonly ?array $guardFields = null,
    ) {}
}
