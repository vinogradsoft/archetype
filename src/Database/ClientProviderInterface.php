<?php
declare(strict_types=1);

namespace Archetype\Database;

interface ClientProviderInterface
{
    public function key(): string;

    /**
     * @param array<string,mixed> $params
     */
    public function register(ClientRegistry $registry, string $name, array $params): void;
}

