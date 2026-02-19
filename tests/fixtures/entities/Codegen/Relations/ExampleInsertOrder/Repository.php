<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleInsertOrder;

interface Repository
{
    public function insertChild(int $id): int;

    public function updateChild(int $id): int;

    public function deleteChild(int $id): int;

    public function insertAfterChild(int $id): int;

    public function updateAfterChild(int $id): int;

    public function deleteAfterChild(int $id): int;

    public function insertParent(int $id): int;

    public function updateParent(int $id): int;

    public function deleteParent(int $id): int;
}
