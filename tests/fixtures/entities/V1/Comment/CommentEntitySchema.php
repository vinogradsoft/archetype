<?php

namespace Archetype\V1\Comment;

use Archetype\Mapper\EntitySchema;

class CommentEntitySchema implements EntitySchema
{

    private const ARGUMENTS_MAP = [
        'getCommentById' => 0
    ];

    private const PRIMARY_KEY_MAP = [
        Comment::class => 'comment_id'
    ];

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
        return $entity->getId();
    }

}