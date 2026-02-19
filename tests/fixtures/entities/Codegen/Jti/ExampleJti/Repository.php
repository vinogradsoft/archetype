<?php
declare(strict_types=1);

namespace Archetype\Codegen\Jti\ExampleJti;

interface Repository
{
    /** @return Animal[] */
    public function getAnimals(): array;

    public function getAnimal(int $id): Animal;

    public function insertAnimal(int $id, string $type, string $name): void;

    public function insertDog(int $id, int $barks): void;

    public function insertCat(int $id, int $lives): void;

    public function updateAnimal(int $id, string $type, string $name): void;

    public function updateDog(int $id, int $barks): void;

    public function updateCat(int $id, int $lives): void;

    public function deleteAnimal(int $id): void;

    public function deleteDog(int $id): void;

    public function deleteCat(int $id): void;
}
