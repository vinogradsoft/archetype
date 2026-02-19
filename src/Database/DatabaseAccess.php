<?php
declare(strict_types=1);

namespace Archetype\Database;

interface DatabaseAccess
{
    public function getUsername(): string;

    public function getPassword(): string;

    public function getDsn(): string;

    /** @return array<int, mixed> */
    public function getOptions(): array;

    /** @return array<int|string, mixed> */
    public function getAttributes(): array;

    public function getName(): string;
}
