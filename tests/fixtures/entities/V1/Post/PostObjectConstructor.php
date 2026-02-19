<?php

namespace Archetype\V1\Post;

use Archetype\Foundation\AbstractDataAccess;
use Archetype\Foundation\AbstractMapper;
use Archetype\Foundation\AbstractObjectConstructor;
use Archetype\Mapper\MapperRegistry;
use Archetype\Util\ArrayList;
use Archetype\Util\Collection;
use Archetype\V1\Comment\Comment;
use Archetype\V1\User\User;
use Archetype\Validator\ValidationSensor;
use ReflectionClass;

class PostObjectConstructor extends AbstractObjectConstructor
{

    private static Post $postPrototype;

    /**
     * WARNING! This is a generated constructor.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @param ValidationSensor $validationSensor
     * @param MapperRegistry $mapperRegistry
     * @param array $converters
     */
    public function __construct(
        ValidationSensor $validationSensor,
        MapperRegistry   $mapperRegistry,
        array            $converters = []
    )
    {
        parent::__construct($validationSensor, $mapperRegistry, $converters);
        if (empty(self::$postPrototype)) {
            self::$postPrototype = unserialize(sprintf('O:%d:"%s":0:{}', 22, 'Archetype\V1\Post\Post'));
        }
    }

    /**
     * @param array $row
     * @param AbstractMapper $mapper
     * @return Post
     * @throws \ReflectionException
     */
    public function buildForPost(array $row, AbstractMapper $mapper): Post
    {
        $postData = $row[Post::class][0] ?? throw  new \RuntimeException('Обязательное поле отсутствует. Ошибка маппинга проверьте xml');
        $post = clone self::$postPrototype;
        $postReflection = new ReflectionClass($post);

        $postReflection->getProperty('id')->setValue(
            $post,
            $id = $postData['post_id'] ?? throw new \RuntimeException('Обязательное поле отсутствует. Ошибка маппинга проверьте xml')
        );
        $this->validationSensor->collect('id', $id, $post);

        $postReflection->getProperty('text')->setValue(
            $post,
            $text = $postData['text'] ?? throw  new \RuntimeException('')
        );
        $this->validationSensor->collect('text', $text, $post);
        $commentsCollection = new ArrayList();
        $comments = $row['comments'] ?? null;
        $postReflection->getProperty('comments')->setValue(
            $post,
            $commentsCollection
        );
        if (!empty($comments)) {
            $this->hydrateComments($commentsCollection, $comments, $this->mapperRegistry->getMapper(Comment::class));
        }

        $id = $postData['author_id'] ?? throw  new \RuntimeException('');
        $user = $this->buildUserAggregate($id, $this->mapperRegistry->getMapper(User::class));
        $postReflection->getProperty('author')->setValue(
            $post,
            $user
        );
        $this->validationSensor->collect('author', $user, $post);

        return $post;
    }

    /**
     * @inheritDoc
     */
    public function entityToDatabase(object $entity): array
    {

    }

    public function commentsToDatabase(): array
    {

    }

    /**
     * @param Collection $comments
     * @param array $rawData
     * @param AbstractMapper $mapper
     * @return void
     */
    public function hydrateComments(Collection $comments, array $rawData, AbstractMapper $mapper): void
    {
        if (empty($rawData)) {
            throw new \RuntimeException('');
        }
        $rows = $rawData;

        foreach ($rows as $index => $row) {
            if ($row['comment_id'] !== null) {
                $comment = $this->buildCommentAggregate($row, $mapper);
                $comments->add($comment);
            }
        }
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

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     *
     * @param array $row
     * @param AbstractMapper $mapper
     * @return Comment
     */
    public function buildCommentAggregate(array $row, AbstractMapper $mapper): Comment
    {
        return $mapper->getCommentById(
            $row['comment_id'],
            static function (int $id, AbstractDataAccess $dataAccess) use ($row) {
                return [Comment::class => [$row]];
            }
        );
    }

}