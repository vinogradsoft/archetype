<?php
declare(strict_types=1);

namespace Archetype\Mapper;

interface EntitySchema
{

    /**
     * @param string $declaredMethod
     * @param mixed ...$arguments
     * @return int|string|null
     */
    public function pkFromArguments(string $declaredMethod, mixed ...$arguments): null|int|string;

    /**
     * @param string $className
     * @param array<string, mixed> $row
     * @return int|string
     */
    public function extractPkFromRow(string $className, array $row): int|string;

    /**
     * @param object $entity
     * @return int|string
     */
    public function pkFromEntity(object $entity): int|string;

}