<?php
declare(strict_types=1);

namespace Archetype\Codegen\Tpc\ExampleTpc;

interface Repository
{
    /** @return Animal[] */
    public function getAnimals(): array;

    public function getAnimal(int $id): Animal;

    public function insertEagle(int $id, string $type, string $name, int $wingSpan): void;

    public function insertPenguin(int $id, string $type, string $name, int $swimSpeed): void;

    public function updateEagle(int $id, string $type, string $name, int $wingSpan): void;

    public function updatePenguin(int $id, string $type, string $name, int $swimSpeed): void;

    public function deleteEagle(int $id): void;

    public function deletePenguin(int $id): void;
}
