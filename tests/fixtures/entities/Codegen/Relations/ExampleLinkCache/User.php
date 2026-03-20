<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleLinkCache;

final class User
{
    private int $id;
    /** @var Project[] */
    private array $projects = [];
}
