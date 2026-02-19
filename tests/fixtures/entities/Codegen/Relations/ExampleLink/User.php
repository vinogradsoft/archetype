<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleLink;

final class User
{
    private int $id;
    /** @var Project[] */
    private array $projects = [];
}
