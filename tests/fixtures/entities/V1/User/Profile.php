<?php
declare(strict_types=1);

namespace Archetype\V1\User;

class Profile
{

    private User $user;
    private int $id;
    private string $name;
    private Age $age;

    /**
     * @param string $userId
     * @param int $id
     * @param string $name
     * @param Age $age
     */
    public function __construct(User $user, int $id, string $name, Age $age)
    {
        $this->user = $user;
        $this->id = $id;
        $this->name = $name;
        $this->age = $age;
    }

    /**
     * @return User
     */
    public function getUser(): User
    {
        return $this->user;
    }

    /**
     * @return string
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return Age
     */
    public function getAge(): Age
    {
        return clone $this->age;
    }

    /**
     * @return int
     */
    public function getId(): int
    {
        return $this->id;
    }

}
