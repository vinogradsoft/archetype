<?php
declare(strict_types=1);

namespace Archetype\Codegen\Projection\ExampleProjection;

final class UserStat
{
    public function __construct(
        public string $status,
        public int $total
    ) {}
}
