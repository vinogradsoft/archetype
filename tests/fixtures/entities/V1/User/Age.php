<?php
declare(strict_types=1);

namespace Archetype\V1\User;

class Age
{

    private int $age;

    /**
     * @param int $age
     */
    public function __construct(int $age)
    {
        $this->age = $age;
    }

    /**
     * @return int
     */
    public function getAge(): int
    {
        return $this->age;
    }

}