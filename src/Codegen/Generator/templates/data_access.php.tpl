<?php
declare(strict_types=1);

namespace {{namespace}};

use Archetype\Database\ClientRegistry;

final class {{class}}
{
    public function __construct(
        private readonly ClientRegistry $clientRegistry
    ) {}

{{body}}
}
