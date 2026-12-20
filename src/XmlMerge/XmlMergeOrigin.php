<?php
declare(strict_types=1);

namespace Archetype\XmlMerge;

final class XmlMergeOrigin
{
    /** @param list<int> $memberLines Source lines of descendant elements in document order. */
    public function __construct(
        public readonly string $mapperKey,
        public readonly string $kind,
        public readonly ?string $id,
        public readonly string $sourceFile,
        public readonly ?string $profile = null,
        public readonly ?int $line = null,
        private readonly array $memberLines = [],
    ) {
    }

    public function lineAt(int $offset, ?int $memberIndex): ?int
    {
        if ($memberIndex !== null && isset($this->memberLines[$memberIndex])) {
            return $this->memberLines[$memberIndex];
        }
        return $this->line > 0 ? $this->line + $offset : null;
    }

    public static function key(
        string $mapperKey,
        string $kind,
        ?string $id = null,
        ?string $profile = null,
    ): string {
        return $mapperKey . '|' . $kind . ($id === null ? '' : '|' . $id) . ($profile === null ? '' : '|' . $profile);
    }
}
