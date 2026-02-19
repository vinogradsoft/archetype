<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExamplePropertyMap;

final class Uuid
{
    public function __construct(
        public readonly string $value
    ) {}

    public static function from(mixed $value): self
    {
        return new self((string)$value);
    }
}
