<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExampleAudit;

interface Repository
{
    public function insertUser(int $id, string $email, int $actorId): int;

    public function updateUser(int $id, string $email, int $actorId): int;

    public function updateUserDynamic(int $id, ?string $email, int $actorId): int;
}
