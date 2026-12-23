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

    /** @internal The mapper is already the outer index. XML cannot contain NUL, even before name validation. */
    public static function localKey(string $kind, ?string $id = null, ?string $profile = null): string
    {
        // Keep the report's lexical order, distinguishing a literal pipe from the profile separator.
        return $kind . ($id === null ? '' : '|' . $id) . ($profile === null ? '' : "|\0" . $profile);
    }
}
