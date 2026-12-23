<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal SQL parameter keys and active dialect branches are tracked separately by SqlPlan. */
final readonly class ParameterBindingPlan
{
    /**
     * @param array<string, ParameterBinding> $inputs Method arguments, named binds and bulk item fields.
     * @param array<int, array<string, ParameterBinding>> $locals Local references by foreach scope.
     * @param array{criteria?:string, projection?:string, pagination?:string} $modifiers Arguments by role.
     * @param array<int, array<string, int>> $conversions Shared value slots per method (0) or foreach declaration.
     */
    public function __construct(
        public array $inputs, public array $locals, public array $modifiers, public array $conversions = [],
    ) {}

    public function input(string $path): ParameterBinding
    {
        return $this->inputs[$path] ?? throw new \LogicException("Missing SQL input plan for '{$path}'");
    }

    /** Iterating a collection or reading a property can switch transaction scopes. */
    public function canInvokeApplication(): bool
    {
        return $this->locals !== [] || array_any($this->inputs, static fn(ParameterBinding $binding): bool =>
            $binding->read?->canInvokeApplication() === true || $binding->embedded?->canInvokeApplication() === true
        );
    }
}
