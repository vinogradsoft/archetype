<?php
declare(strict_types=1);

namespace Archetype\V1\Row;

interface PostRowRepository
{
    /** @return array<int,PostRow> */
    public function getPostRows(int $id): array;
}
