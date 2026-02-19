<?php
declare(strict_types=1);

namespace Archetype\V1\User;

class Project
{

    private int $id;
    private string $name;
    private string|null $description;

    /**
     * @return int
     */
    public function getId(): int
    {
        return $this->id;
    }

    /**
     * @return string
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return string|null
     */
    public function getDescription(): ?string
    {
        return $this->description;
    }

}