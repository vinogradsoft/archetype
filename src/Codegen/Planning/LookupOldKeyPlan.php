<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\PrimaryKeyLookup;

/** @internal Each part of the previous owner key has exactly one verified output column. */
final readonly class LookupOldKeyPlan
{
    /** @param array<string, string> $rowColumns Output column per collection parameter. */
    public function __construct(public PrimaryKeyLookup $source, public array $rowColumns) {}
}
