<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExamplePolicyScope;

interface Repository
{
    /** @return Post[] */
    public function findVisiblePosts(PostScope $scope, PostKeyset $page): array;
}

