<?php
declare(strict_types=1);

namespace Archetype\Database;

/** Register lazy client factories without requiring client lookup or transaction management. */
interface ClientRegistrarInterface
{
    /** @param callable():Client $factory */
    public function register(string $name, callable $factory): void;
}
