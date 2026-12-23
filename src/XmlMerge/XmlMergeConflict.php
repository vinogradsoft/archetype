<?php
declare(strict_types=1);

namespace Archetype\XmlMerge;

final class XmlMergeConflict
{
    public function __construct(
        public readonly string $type,
        public readonly string $mapperKey,
        public readonly string $entityKind,
        public readonly string $entityId,
        public readonly string $currentType,
        public readonly string $incomingType,
        public readonly string $currentFile,
        public readonly string $incomingFile,
        public readonly string $message,
        public readonly ?string $profile = null,
    ) {
    }

    public function mergeKey(): string
    {
        return $this->mapperKey . '|' . $this->entityKind . '|' . $this->entityId
            . ($this->profile === null ? '' : '|' . $this->profile);
    }

    /**
     * @return array<string,string>
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'mapperKey' => $this->mapperKey,
            'entityKind' => $this->entityKind,
            'entityId' => $this->entityId,
            ...($this->profile === null ? [] : ['profile' => $this->profile]),
            'mergeKey' => $this->mergeKey(),
            'currentType' => $this->currentType,
            'incomingType' => $this->incomingType,
            'currentFile' => $this->currentFile,
            'incomingFile' => $this->incomingFile,
            'message' => $this->message,
        ];
    }
}
