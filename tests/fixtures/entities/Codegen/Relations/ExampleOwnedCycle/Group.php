<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleOwnedCycle;

final class Group
{
    private int $id;
    private ?User $owner = null;
}
