<?php

namespace Archetype\V1\Post;

use Archetype\Foundation\AbstractDataAccess;

class PostDataAccess extends AbstractDataAccess
{
    /*
     SELECT p.`id` as post_id, p.author_id, p.text, ac.comment_id, c.text as comment_text, c.user_id as comment_author_id FROM `posts`  as p
    JOIN `assign_coments` as ac ON ac.post_id = p.id
    JOIN `comments` as c ON c.id = ac.comment_id
    WHERE p.`id`=1;

    #################

    SELECT * FROM `posts` WHERE `id`=1;

    ##################

    SELECT c.* FROM `comments`  as c
    JOIN `assign_coments` as ac ON ac.comment_id = c.id
    WHERE ac.post_id = 1;

     */
    public function getPost(int $id, int $page = 0, int $limit = 2): array
    {
        $default = $this->clientRegistry->get('default');
        $post = $default->select(
            'select p.id as post_id, p.author_id, p.text, ac.comment_id, c.text as comment_text, c.user_id as comment_author_id
                    from public.posts p
                             left outer join public.assign_comments ac on ac.post_id = p.id
                             left outer join public.comments c on c.id = ac.comment_id
                    where p.id = :id;',
            [
                'id' => $id,
                /*   'page' => $page,
                   'limit' => $limit*/
            ]
        );

        return [Post::class => $post, 'comments' => $post];
    }

    /**
     * @param array $postData
     * @return int primary key
     */
    public function insertPostsTable(array $postData): int
    {

    }

    /**
     * @param int $postId
     * @param iterable $commentIds
     * @return void
     */
    public function assignComments(int $postId, iterable $commentIds)
    {

    }

}