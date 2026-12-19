<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

/** @internal The same inputs used by the statement's WHERE, ordered by collection key. */
final readonly class WhereOldKeyPlan
{
    /** @param array<string, ParameterBinding> $inputs */
    public function __construct(public array $inputs) {}
}
