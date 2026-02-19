<?php
declare(strict_types=1);

namespace Archetype\V1\User;
/**
 */
class UserRepository implements Repository
{

    private UserMapper $userMapper;

    /**
     * @param UserMapper $userMapper
     */
    public function __construct(UserMapper $userMapper)
    {
        $this->userMapper = $userMapper;
    }

    /**
     * @param int $id
     * @return User
     */
    public function getById(int $id): User
    {
        return $this->userMapper->getUser($id);
    }

}