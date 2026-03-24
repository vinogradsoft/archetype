<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

final class LookupOldKeyPlan
{
    /**
     * @param list<array{paramName: string, property: string}> $lookupArgs
     *   Ordered lookup statement args: each maps a lookup param to an entity ID property.
     * @param array<string, string[]> $rowCandidates
     *   Per relation param: ordered column candidates for reading old key from lookup row.
     *   Order matches CollectionKeyColumnCandidates::forProperty() exactly.
     */
    public function __construct(
        public readonly string $statementId,
        public readonly array $lookupArgs,
        public readonly array $rowCandidates,
    ) {}
}
