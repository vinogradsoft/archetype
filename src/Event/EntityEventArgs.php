<?php
declare(strict_types=1);

namespace Archetype\Event;

use Archetype\Mapper\ChangeTracker;

final class EntityEventArgs
{
    /**
     * @param array<string, bool>|null $updateFields
     */
    public function __construct(
        private readonly ChangeTracker $unitOfWork,
        private readonly object $entity,
        private readonly ?array $updateFields = null
    ) {
    }

    public function getUnitOfWork(): ChangeTracker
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
