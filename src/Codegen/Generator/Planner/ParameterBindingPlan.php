<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

/** @internal SQL parameter keys and active dialect branches are tracked separately by SqlPlan. */
final readonly class ParameterBindingPlan
{
    /**
     * @param array<string, ParameterBinding> $inputs Method arguments, named binds and bulk item fields.
     * @param array<int, array<string, ParameterBinding>> $locals Local references by foreach scope.
     * @param array{criteria?:string, projection?:string, pagination?:string} $modifiers Arguments by role.
     */
    public function __construct(public array $inputs, public array $locals, public array $modifiers) {}

    public function input(string $path): ParameterBinding
    {
        return $this->inputs[$path] ?? throw new \LogicException("Missing SQL input plan for '{$path}'");
    }
}
