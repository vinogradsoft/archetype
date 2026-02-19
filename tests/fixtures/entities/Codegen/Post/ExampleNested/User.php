<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleNested;

final class User
{
    private int $id;
    private int $tenantId;
    private string $username;
    private ?Profile $profile = null;
}
