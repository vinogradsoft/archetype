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
        public readonly ?string $profile = null,
        public readonly ?int $line = null,
    ) {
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
