<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleOwnership;

final class User
{
    private int $id;
    private string $name;
    private ?Profile $profile = null;
    /** @var Project[] */
    private array $projects = [];
}
