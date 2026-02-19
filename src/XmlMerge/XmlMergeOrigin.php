<?php
declare(strict_types=1);

namespace Archetype\XmlMerge;

final class XmlMergeOrigin
{
    public function __construct(
        public readonly string $mapperKey,
        public readonly string $kind,
        public readonly ?string $id,
        public readonly string $sourceFile,
    ) {
    }

    public function key(): string
    {
        if ($this->id === null) {
            return $this->mapperKey . '|' . $this->kind;
        }
        return $this->mapperKey . '|' . $this->kind . '|' . $this->id;
    }
}

