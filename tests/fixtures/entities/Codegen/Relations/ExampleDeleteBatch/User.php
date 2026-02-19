<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleDeleteBatch;

final class User
{
    private int $id;

    /** @var iterable<Project>|null */
    private ?iterable $projects = null;
}
