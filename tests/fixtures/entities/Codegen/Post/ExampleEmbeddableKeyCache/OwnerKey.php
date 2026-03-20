<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleEmbeddableKeyCache;

final class OwnerKey
{
    public function __construct(
        private int $tenantId,
        private int $postId
    ) {}
}
