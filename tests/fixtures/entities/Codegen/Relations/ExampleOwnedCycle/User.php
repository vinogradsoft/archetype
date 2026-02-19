<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleOwnedCycle;

final class User
{
    private int $id;
    private ?Group $group = null;
}
