<?php
declare(strict_types=1);

namespace Archetype\Database;

final class HttpClientProvider implements ClientProviderInterface
{
    #[\Override]
    public function key(): string
    {
        return HttpClientFactory::KEY;
    }

    /**
     * @param array<string,mixed> $params
     */
    #[\Override]
    public function register(ClientRegistry $registry, string $name, array $params): void
    {
        $registry->registerHttp($name, $params);
    }
}

