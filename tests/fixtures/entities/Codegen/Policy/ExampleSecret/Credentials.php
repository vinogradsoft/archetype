<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExampleSecret;

final class Credentials
{
    public function __construct(
        public string $apiKey
    ) {}
}
