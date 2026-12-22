<?php
declare(strict_types=1);

namespace Archetype\XmlMerge;

final readonly class XmlMergeResult
{
    /**
     * @param array<string,string> $mapperKeyByFile All input files, including fully overridden ones, in merge order.
     * @param array<array-key,string> $mergedXml Numeric namespaces become integer keys before validation.
     * @param array<string,XmlMergeOrigin> $origins
     * @param list<XmlMergeConflict> $conflicts
     * @param array<string,list<XmlMergeOrigin>> $repeatedOrigins Only declarations retained more than once.
     */
    public function __construct(
        public array $mapperKeyByFile,
        public array $mergedXml,
        public array $origins,
        public array $conflicts,
        private array $repeatedOrigins,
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

    /** Without an occurrence, return the latest source as shown in the merge report. */
    public function origin(
        string $mapperKey,
        string $kind,
        ?string $id,
        ?string $profile = null,
        ?int $occurrence = null,
    ): ?XmlMergeOrigin {
        $key = XmlMergeOrigin::key($mapperKey, $kind, $id, $profile);
        if ($occurrence !== null && isset($this->repeatedOrigins[$key])) {
            return $this->repeatedOrigins[$key][$occurrence - 1] ?? null;
        }
        if ($occurrence !== null && $occurrence !== 1) {
            return null;
        }
        return $this->origins[$key] ?? null;
    }
}
