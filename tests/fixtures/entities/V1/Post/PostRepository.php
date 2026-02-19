<?php

namespace Archetype\V1\Post;

use Archetype\Foundation\AbstractMapper;

class PostRepository implements Repository
{

    private AbstractMapper $mapper;

    /**
     * @param AbstractMapper $mapper
     */
    public function __construct(AbstractMapper $mapper)
    {
        $this->mapper = $mapper;
    }

    /**
     * @inheritDoc
     */
    public function getPost(int $id, int $page = 0, int $limit = 2): Post
    {
        return $this->mapper->getPost($id, $page, $limit);
    }

}