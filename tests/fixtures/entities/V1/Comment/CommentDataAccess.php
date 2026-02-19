<?php

namespace Archetype\V1\Comment;

use Archetype\Foundation\AbstractDataAccess;

class CommentDataAccess extends AbstractDataAccess
{

    /**
     * @param int $id
     * @return array
     */
    public function getComment(int $id): array
    {
        $default = $this->clientRegistry->get('default');
        $comment = $default->select(
            'SELECT c.id as comment_id,c.text as comment_text,c.user_id as comment_author_id 
                    FROM public.comments c
                    WHERE id =  :id;',
            ['id' => $id]
        );
        return [Comment::class => $comment];
    }

    /**
     * @param array $commentData
     * @return int
     */
    public function insertCommentsTable(array $commentData): int
    {

    }

}