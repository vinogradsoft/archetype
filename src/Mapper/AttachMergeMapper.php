<?php
declare(strict_types=1);

namespace Archetype\Mapper;

interface AttachMergeMapper
{
    public function attach(object $entity): void;

    public function merge(object $entity): object;
}
