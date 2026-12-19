<?php
declare(strict_types=1);

namespace Archetype\Database;

/** Pass the client name and configuration to the factory on first lookup. */
final readonly class ClientFactoryProvider implements ClientProviderInterface
{
    /** @var \Closure(string, array<string,mixed>):Client */
    private \Closure $factory;

    /** @param callable(string, array<string,mixed>):Client $factory */
    public function __construct(private string $key, callable $factory)
    {
        $this->factory = $factory(...);
    }

    #[\Override]
    public function key(): string
    {
        return $this->key;
    }

    /** @param array<string,mixed> $params */
    #[\Override]
    public function register(ClientRegistrarInterface $registry, string $name, array $params): void
    {
        $factory = $this->factory;
        $registry->register($name, static fn() => $factory($name, $params));
    }
}
