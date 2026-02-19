<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleUpdateBatch;

interface Repository
{
    public function updateUser(int $id): int;

    public function updateProject(string $name, int $id): int;

    public function updateProjectsBatch(iterable $items): int;
}
