<?php

declare(strict_types=1);

namespace Archetype\Database;

interface ClientRegistryInterface
{
    public function get(string $name): Client;
    /** @return string[] */
    public function names(): array;
    public function has(string $name): bool;
}