<?php
declare(strict_types=1);

namespace Archetype\V1\Row;

interface UserRowRepository
{
    public function getUserRow(int $id): UserRow;

    public function getUserEmail(int $id): EmailRow;
}
