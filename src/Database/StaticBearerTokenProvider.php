<?php
declare(strict_types=1);

namespace Archetype\Database;

final class StaticBearerTokenProvider implements TokenProvider
{
    public function __construct(
        private readonly string $name,
        private string          $token
    )
    {
    }

    #[\Override]
    public function getName(): string
    {
        return $this->name;
    }

    #[\Override]
    public function getToken(): string
    {
        return $this->token;
    }

    #[\Override]
    public function refresh(): void
    {
    }

    public function setToken(string $token): void
    {
        $this->token = $token;
    }
}
