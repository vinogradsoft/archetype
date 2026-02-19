<?php
declare(strict_types=1);

namespace Archetype\Database;

interface ReturningCapabilityProvider
{
    /**
     * @return array{
     *   status:string,
     *   mode:string,
     *   strict:bool,
     *   driver:?string,
     *   detail?:string
     * }
     */
    public function returningCapability(): array;
}

