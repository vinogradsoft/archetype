<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

final class CrudCurrentKeyPlan
{
    /**
     * Per-param explicit source selection. Planner has already resolved
     * the full precedence chain — renderer only materializes by match.
     *
     * @param list<array{
     *   paramName: string,
     *   sourceKind: CrudCurrentKeySourceKind,
     *   sourceParam: string,
     *   property: ?string,
     * }> $paramSources
     */
    public function __construct(
        public readonly array $paramSources,
    ) {}
}
