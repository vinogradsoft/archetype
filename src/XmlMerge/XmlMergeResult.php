<?php
declare(strict_types=1);

namespace Archetype\XmlMerge;

final readonly class XmlMergeResult
{
    /**
     * @param array<string,string> $mapperKeyByFile All input files, including fully overridden ones, in merge order.
     * @param array<array-key,string> $mergedXml Numeric namespaces become integer keys before validation.
     * @param array<array-key,array<string,XmlMergeOrigin>> $originsByMapper
     * @param list<XmlMergeConflict> $conflicts
     * @param array<array-key,array<string,list<XmlMergeOrigin>>> $repeatedOrigins Only declarations retained more than once.
     */
    public function __construct(
        public array $mapperKeyByFile,
        public array $mergedXml,
        private array $originsByMapper,
        public array $conflicts,
        private array $repeatedOrigins,
    ) {
    }

    public function hasConflicts(): bool
    {
        return $this->conflicts !== [];
    }

    /** @return \Generator<int, XmlMergeOrigin> Latest declarations in merge report order. */
    public function origins(): \Generator
    {
        // Only reports need sorting. Include the separator so e.g. App\Sub precedes App|mapper.
        $groups = [];
        foreach ($this->originsByMapper as $mapperKey => $origins) {
            $groups[$mapperKey . '|'] = $origins;
        }
        ksort($groups, \SORT_STRING);
        foreach ($groups as $origins) {
            ksort($origins, \SORT_STRING);
            foreach ($origins as $origin) {
                yield $origin;
            }
        }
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
        $key = XmlMergeOrigin::localKey($kind, $id, $profile);
        if ($occurrence !== null && isset($this->repeatedOrigins[$mapperKey][$key])) {
            return $this->repeatedOrigins[$mapperKey][$key][$occurrence - 1] ?? null;
        }
        if ($occurrence !== null && $occurrence !== 1) {
            return null;
        }
        return $this->originsByMapper[$mapperKey][$key] ?? null;
    }
}
