<?php
declare(strict_types=1);

namespace Archetype\Mapper;

/** A mapper that tracks entities in the same context for its entire lifetime. */
interface ManagedMapper
{
    public function sessionContext(): SessionContext;
}
