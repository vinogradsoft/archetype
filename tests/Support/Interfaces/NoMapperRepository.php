<?php
declare(strict_types=1);

namespace Test\Support\Interfaces;

use Archetype\Mapping\Select;

interface NoMapperRepository
{
    #[Select(sql: 'SELECT 1')]
    public function dummy(): int;
}
