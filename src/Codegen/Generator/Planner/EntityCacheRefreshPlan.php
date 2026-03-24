<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

final class EntityCacheRefreshPlan
{
    /**
     * @param list<array{paramName: string, property: string}> $paramPropertyMap
     *   Ordered by statement's orderedParams() — NOT by id columns.
     */
    public function __construct(
        public readonly string $statementId,
        public readonly array $paramPropertyMap,
    ) {}
}
