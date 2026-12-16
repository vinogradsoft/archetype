<?php
declare(strict_types=1);

namespace Archetype\V1\Post;

use Archetype\V1\User\User;

interface Repository
{

    /**
     * @param int $id
     * @param int $page
     * @param int $limit
     * @return Post
     */
    public function getPost(int $id, int $page = 0, int $limit = 2): Post;

    /**
     * @param int $id
     * @return array
     */
    public function getCommentsByPostId(int $id): array;

    /**
     * @param int $id
     * @return User
     */
    public function getUserById(int $id): User;

}
