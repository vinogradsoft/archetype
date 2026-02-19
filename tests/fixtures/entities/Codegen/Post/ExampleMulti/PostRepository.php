<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleMulti;

interface PostRepository
{
    public function getPost(int $id): Post;
}
