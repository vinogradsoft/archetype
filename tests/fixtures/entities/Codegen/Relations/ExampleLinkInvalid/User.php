<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleLinkInvalid;

final class User
{
    private int $id;
    /** @var Project[] */
    private array $projects = [];
}
