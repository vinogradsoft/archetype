<?php
declare(strict_types=1);

namespace Archetype\XmlMerge;

final class XmlMergeResult
{
    /** @var list<XmlMergeOrigin> */
    public readonly array $originEntries;

    /**
     * @param list<string> $files
     * @param array<string,string> $mergedXml
     * @param array<string,string> $origins
     * @param list<XmlMergeConflict> $conflicts
     * @param list<XmlMergeOrigin>|null $originEntries
     */
    public function __construct(
        public readonly array $files,
        public readonly array $mergedXml,
        public readonly array $origins,
        public readonly array $conflicts,
        ?array $originEntries = null,
    ) {
        $this->originEntries = $originEntries ?? $this->buildOriginEntries($this->origins);
    }

    public function hasConflicts(): bool
    {
        return $this->conflicts !== [];
    }

    public function sourceOfMapper(string $mapperKey): ?string
    {
        return $this->sourceOf($mapperKey, 'mapper', null);
    }

    public function sourceOf(string $mapperKey, string $kind, ?string $id): ?string
    {
        $key = $this->originKey($mapperKey, $kind, $id);
        return $this->origins[$key] ?? null;
    }

    private function originKey(string $mapperKey, string $kind, ?string $id): string
    {
        if ($id === null) {
            return $mapperKey . '|' . $kind;
        }
        return $mapperKey . '|' . $kind . '|' . $id;
    }

    /**
     * @param array<string,string> $origins
     * @return list<XmlMergeOrigin>
     */
    private function buildOriginEntries(array $origins): array
    {
        $entries = [];
        foreach ($origins as $key => $source) {
            $parts = explode('|', $key, 3);
            if (count($parts) < 2) {
                continue;
            }
            $mapperKey = $parts[0];
            $kind = $parts[1];
            $id = $parts[2] ?? null;
            $entries[] = new XmlMergeOrigin($mapperKey, $kind, $id, $source);
        }
        return $entries;
    }
}
