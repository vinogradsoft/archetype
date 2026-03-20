<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleEmbeddableKeyCache;

final class Comment
{
    private int $id;
    private ?OwnerKey $ownerKey = null;
    private string $body;
}
