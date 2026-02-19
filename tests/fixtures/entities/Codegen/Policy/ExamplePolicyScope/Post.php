<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExamplePolicyScope;

final class Post
{
    public function __construct(
        public int $id,
        public int $authorId,
        public string $title
    ) {}
}

