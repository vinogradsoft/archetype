<?php
declare(strict_types=1);

namespace Archetype\Database;

interface HttpAccess
{
    public function getBaseUri(): string;

    /** @return array<string,string> */
    public function getDefaultHeaders(): array;

    public function getTokenProvider(): ?TokenProvider;

    public function getName(): string;
}
