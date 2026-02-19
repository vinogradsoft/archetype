<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class ParamIr
{
    public function __construct(
        private readonly string $name,
        private readonly int $position
    ) {}

    public function getName(): string
    {
        return $this->name;
    }

    public function getPosition(): int
    {
        return $this->position;
    }
}
