<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleDetachBatch;

interface Repository
{
    public function deleteUser(User $user): int;

    public function detachProjectsBatch(iterable $items): int;
}
