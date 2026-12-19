<?php
declare(strict_types=1);

namespace Archetype\Database;

final class PdoMyClientProvider implements ClientProviderInterface
{
    #[\Override]
    public function key(): string
    {
        return PdoClientFactory::MYSQL;
    }

    /**
     * @param array<string,mixed> $params
     */
    #[\Override]
    public function register(ClientRegistry $registry, string $name, array $params): void
    {
        $registry->registerPdoMy($name, $params);
    }
}

