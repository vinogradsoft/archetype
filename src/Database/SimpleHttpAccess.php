<?php
declare(strict_types=1);

namespace Archetype\Database;

final class SimpleHttpAccess implements HttpAccess
{
    public function __construct(
        private readonly string         $name,
        private readonly string         $baseUri,
        /** @var array<string,string> */
        private readonly array          $defaultHeaders = [],
        private readonly ?TokenProvider $tokenProvider = null,
    )
    {
    }

    public function getBaseUri(): string
    {
        return rtrim($this->baseUri, '/');
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @return array<string,string> */
    public function getDefaultHeaders(): array
    {
        return $this->defaultHeaders;
    }

    public function getTokenProvider(): ?TokenProvider
    {
        return $this->tokenProvider;
    }
}
