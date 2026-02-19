<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleDeleteBatch;

interface Repository
{
    public function deleteUser(int $id): int;

    public function deleteProject(int $id): int;

    public function deleteProjectsBatch(iterable $items): int;
}
