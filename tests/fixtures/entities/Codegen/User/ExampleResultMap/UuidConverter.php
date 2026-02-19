<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleResultMap;

final class UuidConverter
{
    public function from(mixed $value): Uuid
    {
        return new Uuid((string)$value);
    }

    public function to(mixed $value): mixed
    {
        return (string)$value;
    }
}
