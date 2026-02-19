<?php
declare(strict_types=1);

namespace Archetype\Codegen\Fetch\ExampleFetchProfile;

final class User
{
    private int $id;
    private string $email;
    private ?Profile $profile = null;
}
