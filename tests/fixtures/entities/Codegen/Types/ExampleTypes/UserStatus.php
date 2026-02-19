<?php
declare(strict_types=1);

namespace Archetype\Codegen\Types\ExampleTypes;

enum UserStatus: string
{
    case Active = 'active';
    case Blocked = 'blocked';
}
