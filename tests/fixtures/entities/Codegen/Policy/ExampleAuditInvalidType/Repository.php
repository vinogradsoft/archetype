<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExampleAuditInvalidType;

interface Repository
{
    public function insertUser(int $id, string $email, array $actorId): int;
}
