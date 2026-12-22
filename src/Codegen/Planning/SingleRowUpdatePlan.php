<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\ResultMapIr;

/** @internal Only a single row with a matching managed instance can acknowledge these bindings. */
final readonly class SingleRowUpdatePlan
{
    /**
     * @param list<string> $keyBindings SQL parameters in identity order.
     * @param array<string, string> $fields Snapshot property to actual SQL parameter.
     */
    public function __construct(
        public ResultMapIr $map,
        public string $argument,
        public array $keyBindings,
        public array $fields,
        public bool $masked,
    ) {}
}
