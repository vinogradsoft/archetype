<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleInsertBatch;

interface Repository
{
    public function insertUser(int $id, string $email): int;

    public function insertProject(int $id, int $userId, string $name): int;

    public function insertProjectsBatch(iterable $items): int;
}
