<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

final class BatchEmissionPlan
{
    public function __construct(
        public readonly BatchEmissionPath $path,
    ) {}
}
