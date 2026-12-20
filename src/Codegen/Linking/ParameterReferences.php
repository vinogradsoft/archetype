<?php
declare(strict_types=1);

namespace Archetype\Codegen\Linking;

/** @internal Logical names only. Physical column and property reads belong to planning. */
final readonly class ParameterReferences
{
    /**
     * @param array<string, array{string, ?string}> $paths Original path => argument and member.
     * @param array{criteria?:string, projection?:string, pagination?:string} $modifiers
     */
    public function __construct(public array $paths, public array $modifiers) {}
}
