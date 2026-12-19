<?php
declare(strict_types=1);

namespace Archetype\Database;

final class PdoPgClientProvider implements ClientProviderInterface
{
    #[\Override]
    public function key(): string
    {
        return PdoClientFactory::PGSQL;
    }

    /**
     * @param array<string,mixed> $params
     */
    #[\Override]
    public function register(BuiltInClientRegistrarInterface $registry, string $name, array $params): void
    {
        $registry->registerPdoPg($name, $params);
    }
}

