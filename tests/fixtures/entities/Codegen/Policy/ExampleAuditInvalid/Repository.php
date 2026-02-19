<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExampleAuditInvalid;

interface Repository
{
    public function insertUser(int $id, string $email): int;
}
