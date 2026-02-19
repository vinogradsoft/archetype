<?php
declare(strict_types=1);

namespace Archetype\Codegen\Sti\ExampleSti;

interface Repository
{
    /** @return Animal[] */
    public function getAnimals(): array;

    public function getAnimal(int $id): Animal;
}
