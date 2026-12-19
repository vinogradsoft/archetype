<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

/**
 * @internal Ordered sources for a collection key, identity or primary-key lookup.
 * @phpstan-type Source array{sourceKind: KeySourceKind, sourceParam: string, property: ?string}
 */
final readonly class StatementKeyPlan
{
    /** @param list<array{paramName: string, sourceKind: KeySourceKind, sourceParam: string, property: ?string}> $paramSources */
    public function __construct(public array $paramSources) {}
}
