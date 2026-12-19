<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\ResultMapIr;

/** @internal A reversible write, whether assigned by a statement or its graph. */
final readonly class InsertKeyPlan
{
    public function __construct(
        public string $property,
        public ?ResultMapIr $map,
        public ?string $setter,
        public ?string $rollbackGetter,
        public bool $verify,
    ) {}
}
