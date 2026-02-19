<?php
declare(strict_types=1);

namespace Archetype\V1\Comment;

use Archetype\V1\User\User;

interface Repository
{
    /**
     * @param int $id
     * @return Comment
     */
    public function getCommentById(int $id): Comment;

    /**
     * @param int $id
     * @return User
     */
    public function getUserById(int $id): User;
}
