<?php
declare(strict_types=1);

namespace Archetype\E2E\UserProjectsDetach;

interface Repository
{
    public function deleteUser(int $id): void;

    public function detachProjectsBatch(iterable $items): void;
}
