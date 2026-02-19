<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExampleSoftDelete;

final class Scope
{
    public function __construct(
        public int $tenantId
    ) {}
}
