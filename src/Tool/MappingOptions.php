<?php
declare(strict_types=1);

namespace Archetype\Tool;

/** Input shared by commands that compile mappings. */
readonly class MappingOptions
{
    /** @param list<string> $inputPaths */
    public function __construct(
        public array $inputPaths,
        public ?string $autoloadPath = null,
        public ?string $interface = null,
        public ?string $profile = null,
        public ?string $fetchProfile = null,
        public string $autoloadPolicy = 'repo',
        public ?string $dialect = null,
    ) {}
}
