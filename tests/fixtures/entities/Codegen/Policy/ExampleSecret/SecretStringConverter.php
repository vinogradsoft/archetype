<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExampleSecret;

final class SecretStringConverter
{
    public function from(mixed $value): string
    {
        return (string)$value;
    }

    public function to(mixed $value): mixed
    {
        return (string)$value;
    }
}
