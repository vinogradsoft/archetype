<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class XmlMergeOptions
{
    /** @param list<string> $inputPaths */
    public function __construct(
        public readonly array $inputPaths,
        public readonly ?string $outDir = null,
        public readonly ?string $reportOut = null,
        public readonly bool $pretty = false,
        public readonly bool $strict = false,
    ) {
    }
}

