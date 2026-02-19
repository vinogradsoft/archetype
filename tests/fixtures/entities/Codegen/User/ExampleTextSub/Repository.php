<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleTextSub;

interface Repository
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function selectUsers(string $orderBy): array;
}
