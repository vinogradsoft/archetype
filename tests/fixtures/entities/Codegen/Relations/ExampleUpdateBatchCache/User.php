<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleUpdateBatchCache;

final class User
{
    public int|string|null $id = null;
    /** @var Project[] */
    public array $projects = [];
}
