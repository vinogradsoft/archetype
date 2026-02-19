<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExampleSoftDelete;

final class User
{
    public function __construct(
        public int $id,
        public string $email
    ) {}
}
