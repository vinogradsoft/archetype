<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

final class CurrentKeyPlan
{
    /**
     * @param array<string, string> $paramProperties paramName → validated property name
     */
    public function __construct(
        public readonly array $paramProperties,
    ) {}
}
