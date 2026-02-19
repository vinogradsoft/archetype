<?php
declare(strict_types=1);

namespace Archetype\E2E\PessimisticLock;

interface Repository
{
    public function getUser(int $id): array;
}
