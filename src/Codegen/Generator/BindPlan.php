<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

final class BindPlan
{
    /**
     * @param array<string, string> $bindings
     * @param array<string, string> $replacements
     */
    public function __construct(
        public readonly array $bindings,
        public readonly array $replacements,
        public readonly bool $simple
    ) {}
}
