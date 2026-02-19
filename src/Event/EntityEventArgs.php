<?php
declare(strict_types=1);

namespace Archetype\Event;

use Archetype\Mapper\UnitOfWork;

final class EntityEventArgs
{
    /**
     * @param array<string, bool>|null $updateFields
     */
    public function __construct(
        private readonly UnitOfWork $unitOfWork,
        private readonly object $entity,
        private readonly ?array $updateFields = null
    ) {
    }

    public function getUnitOfWork(): UnitOfWork
    {
        return $this->unitOfWork;
    }

    public function getEntity(): object
    {
        return $this->entity;
    }

    /**
     * @return array<string, bool>|null
     */
    public function getUpdateFields(): ?array
    {
        return $this->updateFields;
    }
}
