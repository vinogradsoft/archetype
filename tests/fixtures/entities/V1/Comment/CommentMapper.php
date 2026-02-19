<?php

namespace Archetype\V1\Comment;

use Archetype\Foundation\AbstractMapper;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\OperationState;

class CommentMapper extends AbstractMapper
{

    /**
     * @param int $id
     * @param \Closure|null $extractor
     * @return Comment
     */
    public function getCommentById(int $id, ?\Closure $extractor = null): Comment
    {
        if ($entity = $this->identityMap->get(
            $this->entitySchema->pkFromArguments('getCommentById', $id)
        )) {
            return $entity;
        }

        if ($extractor !== null) {
            $data = $extractor($id, $this->dataAccess);
        } else {
            $data = $this->dataAccess->getComment($id);
        }
        $entity = $this->objectConstructor->buildForComment($data, $this);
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
        $data = $this->objectConstructor->entityToDatabase($entity);
        $id = $this->dataAccess->insertCommentsTable($data);
        $entity->setId($id);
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