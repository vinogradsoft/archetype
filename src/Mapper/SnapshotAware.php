<?php
declare(strict_types=1);

namespace Archetype\Mapper;

interface SnapshotAware
{
    public function setSnapshotMap(SharedSnapshotMap $snapshotMap): void;
}
