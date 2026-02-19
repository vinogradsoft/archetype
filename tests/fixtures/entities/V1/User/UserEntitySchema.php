<?php

namespace Archetype\V1\User;

use Archetype\Mapper\EntitySchema;

/**
 */
class UserEntitySchema implements EntitySchema
{

    private const ARGUMENTS_MAP = [
        'getUser' => 0
    ];

    private const PRIMARY_KEY_MAP = [
        User::class => 'id'
    ];

    private array $indexes = [];

    /**
     * @inheritDoc
     */
    public function pkFromArguments(string $declaredMethod, ...$arguments): null|int|string
    {
        return $arguments[self::ARGUMENTS_MAP[$declaredMethod]];
    }

    /**
     * @inheritDoc
     */
    public function extractPkFromRow(string $className, array $row): int|string
    {
        return $row[self::PRIMARY_KEY_MAP[$className]];
    }

    /**
     * @inheritDoc
     */
    public function pkFromEntity(object $entity): int|string
    {
        /*  $id = $entity->getId();
          $this->indexes[$entity->getEmail()->getEmail()] = $id;*/
        return $entity->getId();
    }

}