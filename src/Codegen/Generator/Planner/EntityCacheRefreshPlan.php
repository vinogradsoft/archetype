<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

final class EntityCacheRefreshPlan
{
    /**
     * @param list<array{paramName: string, property: string}> $paramPropertyMap
     *   In DataAccess method signature order.
     */
    public function __construct(
        public readonly string $statementId,
        public readonly array $paramPropertyMap,
    ) {}
}
