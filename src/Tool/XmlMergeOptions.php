<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class XmlMergeOptions
{
    public function __construct(
        public readonly string $inPath,
        public readonly ?string $outDir = null,
        public readonly ?string $reportOut = null,
        public readonly bool $pretty = false,
        public readonly bool $strict = false,
    ) {
    }
}

