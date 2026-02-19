<?php
declare(strict_types=1);

namespace Archetype\E2E\PolicyScopeKeyset;

interface Repository
{
    /** @return Post[] */
    public function findVisiblePosts(PostScope $scope, PostKeyset $page): array;
}
