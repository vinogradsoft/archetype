<?php
declare(strict_types=1);

namespace Archetype\Database;

interface ClientProviderInterface
{
    public function key(): string;

    /**
     * Existing providers may use the full registry. Implementations that only install
     * factories can accept ClientRegistrarInterface here by parameter contravariance.
     *
     * @param array<string,mixed> $params
     */
    public function register(ClientRegistry $registry, string $name, array $params): void;
}

