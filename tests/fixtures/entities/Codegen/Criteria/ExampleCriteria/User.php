<?php
declare(strict_types=1);

namespace Archetype\Codegen\Criteria\ExampleCriteria;

final class User
{
    public function __construct(
        public int $id,
        public string $email,
        public string $status
    ) {}
}
