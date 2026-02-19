<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleInsertBatch;

final class User
{
    private int $id;
    private string $email;

    /** @var iterable<Project>|null */
    private ?iterable $projects = null;
}
