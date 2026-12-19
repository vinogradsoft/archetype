<?php
declare(strict_types=1);

namespace Archetype\Event;

use Archetype\Mapper\ChangeTracker;
use Archetype\Mapper\FlushOptions;

final class FlushEventArgs
{
    public function __construct(
        private readonly ChangeTracker $unitOfWork,
        private readonly FlushOptions $flushOptions,
        private readonly int $insertCount,
        private readonly int $updateCount,
        private readonly int $removeCount,
        private readonly int $orphanRemovalCount
    ) {
    }

    public function getUnitOfWork(): ChangeTracker
    {
        return $this->unitOfWork;
    }

    public function getFlushOptions(): FlushOptions
    {
        return $this->flushOptions;
    }

    public function getInsertCount(): int
    {
        return $this->insertCount;
    }

    public function getUpdateCount(): int
    {
        return $this->updateCount;
    }

    public function getRemoveCount(): int
    {
        return $this->removeCount;
    }

    public function getOrphanRemovalCount(): int
    {
        return $this->orphanRemovalCount;
    }

    public function getPendingCount(): int
    {
        return $this->insertCount + $this->updateCount + $this->removeCount + $this->orphanRemovalCount;
    }
}
