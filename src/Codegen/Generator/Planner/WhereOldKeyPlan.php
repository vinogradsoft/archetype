<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

final class WhereOldKeyPlan
{
    /**
     * Per-param filtered WHERE tokens, preserving discovery order
     * (by updateId traversal, by token order within statement).
     *
     * Tokens are already filtered: current-property tokens excluded.
     *
     * @param array<string, list<array{statementId: string, token: string}>> $paramTokens
     *   paramName => ordered list of {statementId, token} tuples
     */
    public function __construct(
        public readonly array $paramTokens,
    ) {}
}
