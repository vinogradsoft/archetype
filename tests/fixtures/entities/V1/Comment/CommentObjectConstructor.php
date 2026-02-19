<?php

namespace Archetype\V1\Comment;

use Archetype\Foundation\AbstractMapper;
use Archetype\Foundation\AbstractObjectConstructor;
use Archetype\Mapper\MapperRegistry;
use Archetype\V1\User\User;
use ReflectionClass;

class CommentObjectConstructor extends AbstractObjectConstructor
{

    private static Comment $commentPrototype;

    /**
     * WARNING! This is a generated constructor.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @param MapperRegistry $mapperRegistry
     * @param array $converters
     */
    public function __construct(
        MapperRegistry   $mapperRegistry,
        array            $converters = []
    )
    {
        parent::__construct( $mapperRegistry, $converters);
        if (empty(self::$commentPrototype)) {
            self::$commentPrototype = unserialize(sprintf('O:%d:"%s":0:{}', 28, 'Archetype\V1\Comment\Comment'));
        }
    }

    public function buildForComment(array $row, AbstractMapper $mapper): Comment
    {
        $commentData = $row[Comment::class][0] ?? throw  new \RuntimeException('Обязательное поле отсутствует. Ошибка маппинга проверьте xml');
        $comment = clone self::$commentPrototype;
        $commentReflection = new ReflectionClass($comment);

        $commentReflection->getProperty('id')->setValue(
            $comment,
            $text = $commentData['comment_id'] ?? throw  new \RuntimeException('')
        );

        $commentReflection->getProperty('text')->setValue(
            $comment,
            $text = $commentData['comment_text'] ?? throw  new \RuntimeException('')
        );

        $id = $commentData['comment_author_id'] ?? throw  new \RuntimeException('');
        $user = $this->buildUserAggregate($id, $this->mapperRegistry->getMapper(User::class));

        $commentReflection->getProperty('author')->setValue(
            $comment,
            $user
        );

        return $comment;
    }

    public function entityToDatabase(object $entity): array
    {

    }

    /**
     * @param int $id
     * @param AbstractMapper $mapper
     * @return User
     */
    private function buildUserAggregate(int $id, AbstractMapper $mapper): User
    {
        return $mapper->getUser($id);
    }

}