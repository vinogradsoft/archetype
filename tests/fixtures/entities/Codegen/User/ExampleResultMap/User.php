<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleResultMap;

final class User
{
    public int $id;
    public ?Uuid $uuid = null;
    public bool $active;
}
