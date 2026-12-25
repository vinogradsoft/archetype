<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

/** @internal A flat SET proof retains the original target tokens as well as the folded SQL facts. */
final readonly class FieldTargets
{
    /** @param array<string, array<string, true>> $guards Raw column token to every fields.* key that assigns it. */
    public function __construct(
        public ?StatementAnalysis $analysis,
        public array $guards = [],
        public ?string $extraColumn = null,
        public ?string $unknownField = null,
    ) {}
}
