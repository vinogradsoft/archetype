<?php
declare(strict_types=1);

namespace Archetype\XmlMerge;

final readonly class XmlMergeResult
{
    /**
     * @param array<string,string> $mapperKeyByFile All input files, including fully overridden ones, in merge order.
     * @param array<string,string> $mergedXml
     * @param array<string,XmlMergeOrigin> $origins
     * @param list<XmlMergeConflict> $conflicts
     */
    public function __construct(
        public array $mapperKeyByFile,
        public array $mergedXml,
        public array $origins,
        public array $conflicts,
    ) {
    }

    public function hasConflicts(): bool
    {
        return $this->conflicts !== [];
    }

    public function sourceOf(
        string $mapperKey,
        string $kind = 'mapper',
        ?string $id = null,
        ?string $profile = null,
    ): ?string {
        return $this->origin($mapperKey, $kind, $id, $profile)?->sourceFile;
    }

    public function origin(string $mapperKey, string $kind, ?string $id, ?string $profile = null): ?XmlMergeOrigin
    {
        return $this->origins[XmlMergeOrigin::key($mapperKey, $kind, $id, $profile)] ?? null;
    }
}
