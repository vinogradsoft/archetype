<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class EmbeddableRefIr
{
    public function __construct(
        private readonly string $property,
        private readonly string $mapId,
        private readonly ?string $columnPrefix
    ) {}

    public function getProperty(): string
    {
        return $this->property;
    }

    public function getMapId(): string
    {
        return $this->mapId;
    }

    public function getColumnPrefix(): ?string
    {
        return $this->columnPrefix;
    }
}
