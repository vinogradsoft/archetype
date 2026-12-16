<?php

namespace Archetype\Mapper;

use Archetype\Event\EventManager;

class EntityManager
{

    private UnitOfWork $unitOfWork;

    public function __construct(UnitOfWork $unitOfWork)
    {
        $this->unitOfWork = $unitOfWork;
    }

    /**
     * @param object $entity
     * @return void
     */
    public function add(object $entity): void
    {
        $this->unitOfWork->insert($entity);
    }

    /**
     * @param object $entity
     * @return void
     */
    public function persist(object $entity): void
    {
        $this->unitOfWork->update($entity);
    }

    /**
     * @param iterable<object> $entities
     * @param callable(array<object>):mixed|null $bulkOperation
     */
    public function persistAll(
        iterable $entities,
        ?callable $bulkOperation = null,
        int $bulkThreshold = 50,
        int $flushEvery = 100,
        ?FlushOptions $flushOptions = null
    ): int
    {
        return $this->unitOfWork->persistAll($entities, $bulkOperation, $bulkThreshold, $flushEvery, $flushOptions);
    }

    /**
     * @param object $entity
     * @return void
     */
    public function delete(object $entity): void
    {
        $this->unitOfWork->remove($entity);
    }

    /**
     * @param iterable<object> $entities
     * @param callable(array<object>):mixed|null $bulkOperation
     */
    public function deleteAll(
        iterable $entities,
        ?callable $bulkOperation = null,
        int $bulkThreshold = 50,
        int $flushEvery = 100,
        ?FlushOptions $flushOptions = null
    ): int
    {
        return $this->unitOfWork->removeAll($entities, $bulkOperation, $bulkThreshold, $flushEvery, $flushOptions);
    }

    /**
     * @param object $entity
     * @return void
     */
    public function attach(object $entity): void
    {
        $this->unitOfWork->attach($entity);
    }

    /**
     * @param object $entity
     * @return object
     */
    public function merge(object $entity): object
    {
        return $this->unitOfWork->merge($entity);
    }

    /**
     * @param object $owner
     * @param string $relation
     * @param iterable<object> $items
     * @return void
     */
    public function removeOrphans(object $owner, string $relation, iterable $items): void
    {
        $this->unitOfWork->removeOrphans($owner, $relation, $items);
    }

    /**
     * @param object $owner
     * @param string $relation
     * @return void
     */
    public function removeOrphansByOwner(object $owner, string $relation): void
    {
        $this->unitOfWork->removeOrphansByOwner($owner, $relation);
    }

    /**
     * @return void
     * @throws \Exception
     */
    public function flush(): void
    {
        $this->unitOfWork->flush();
    }

    /**
     * @return mixed
     */
    public function getRepository(string $class): mixed
    {
        return null;
    }

    /**
     * @return UnitOfWork
     */
    public function getUnitOfWork(): UnitOfWork
    {
        return $this->unitOfWork;
    }

    public function setEventManager(?EventManager $eventManager): void
    {
        $this->unitOfWork->setEventManager($eventManager);
    }

    public function getEventManager(): ?EventManager
    {
        return $this->unitOfWork->getEventManager();
    }

}
