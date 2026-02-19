<?php

namespace Archetype\V1\Post;

use Archetype\Foundation\AbstractMapper;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\OperationState;
use Archetype\Util\Collection;

class PostMapper extends AbstractMapper
{

    /**
     * @param int $id
     * @param int $page
     * @param int $limit
     * @param \Closure|null $extractor
     * @return Post
     */
    public function getPost(int $id, int $page = 0, int $limit = 2, ?\Closure $extractor = null): Post
    {
        if ($entity = $this->identityMap->get(
            $this->entitySchema->pkFromArguments('getPost', $id, $page, $limit)
        )) {
            return $entity;
        }

        if ($extractor !== null) {
            $data = $extractor($id, $page, $limit, $this->dataAccess);
        } else {
            $data = $this->dataAccess->getPost($id, $page, $limit);
        }
        $entity = $this->objectConstructor->buildForPost($data, $this);
        $this->identityMap->add($this->entitySchema->pkFromEntity($entity), $entity);
        return $entity;
    }

    /**
     * @inheritDoc
     */
    public function insert(
        object         $entity,
        array          &$insert,
        array          &$update,
        array          &$delete,
        MapperRegistry $mapperRegistry,
        OperationState $operationState
    ): void
    {
        $operationState->addToInsertionProcess($entity);
        $author = $entity->getAuthor();
        if ($operationState->getStatus($author) === OperationState::STATUS_NO_PROCESS) {
            $this->operationForAnExternalEntity(
                $author,
                $insert,
                $update,
                $delete,
                $mapperRegistry,
                $operationState
            );
        }
        /*
         */
        $data = $this->objectConstructor->entityToDatabase($entity);
        $id = $this->dataAccess->insertPostsTable($data);
        $entity->setId($id);

        if ($comments = $entity->getComments()) {
            $this->operationForAnExternalCollection(
                $entity,
                $comments,
                $insert,
                $update,
                $delete,
                $mapperRegistry,
                $operationState
            );
        }
    }

    /**
     * @param object $entity
     * @param Collection $collection
     * @param array $insert
     * @param array $update
     * @param array $delete
     * @param MapperRegistry $mapperRegistry
     * @param OperationState $operationState
     * @return void
     */
    protected function operationForAnExternalCollection(
        object         $entity,
        Collection     $collection,
        array          &$insert,
        array          &$update,
        array          &$delete,
        MapperRegistry $mapperRegistry,
        OperationState $operationState
    ): void
    {
        $ids = $collection->getGenerator(
            static function ($key, $value) use (
                &$insert,
                &$update,
                &$delete,
                $mapperRegistry,
                $operationState
            ) {
                $this->operationForAnExternalEntity(
                    $value,
                    $insert,
                    $update,
                    $delete,
                    $mapperRegistry,
                    $operationState
                );
                yield $value->getId();
            }
        );
        /*
         */
        $this->dataAccess->assignComments($entity->getId(), $ids);
    }

    /**
     * @inheritDoc
     */
    protected function operationForAnExternalEntity(
        object         $entity,
        array          &$insert,
        array          &$update,
        array          &$delete,
        MapperRegistry $mapperRegistry,
        OperationState $operationState
    ): void
    {
        $id = $entity->getId();
        $mapper = $mapperRegistry->getMapper($entity::class);
        if (array_key_exists($id, $insert)) {
            unset($insert[$id]);
            $mapper->insert($entity, $insert, $update, $delete, $mapperRegistry, $operationState);
        } elseif (array_key_exists($id, $update)) {
            unset($update[$id]);
            $mapper->update($entity, $insert, $update, $delete, $mapperRegistry, $operationState);
        } elseif (array_key_exists($id, $delete)) {
            throw new \RuntimeException('объект должен быть удален но обязателен.');
        } elseif (!$mapper->contains($entity)) {
            $mapper->insert($entity, $insert, $update, $delete, $mapperRegistry, $operationState);
        }
    }

}