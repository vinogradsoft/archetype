<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

final class OldKeyLookupPlan
{
    /**
     * @param string[] $paramOrder
     * @param array<string, string> $paramColumns
     */
    public function __construct(
        public readonly string $statementId,
        public readonly array $paramOrder,
        public readonly array $paramColumns,
    ) {}
}
