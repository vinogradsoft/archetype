<?php
declare(strict_types=1);

namespace Archetype\E2E\PessimisticLock;

final class User
{
    public readonly int $id;
    public string $name;
}
