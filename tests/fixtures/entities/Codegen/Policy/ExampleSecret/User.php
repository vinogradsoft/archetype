<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExampleSecret;

final class User
{
    private int $id;
    private string $email;
    private ?string $token = null;
    private ?Credentials $credentials = null;
}
