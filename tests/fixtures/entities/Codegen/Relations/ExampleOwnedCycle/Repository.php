<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleOwnedCycle;

interface Repository
{
    public function getGroup(int $id): Group;

    public function getOwner(int $id): User;
}
