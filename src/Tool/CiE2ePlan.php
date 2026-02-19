<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class CiE2ePlan
{
    /**
     * @param list<list<string>>|null $commands argv list for each phpunit invocation (no shell).
     * @param list<array{
     *   phpunit:array{path:string,dev:int,ino:int,hash:string},
     *   target:array{path:string,dev:int,ino:int,hash:string}
     * }>|null $commandSignatures
     */
    public function __construct(
        public readonly bool $skip,
        public readonly ?string $skipReason,
        public readonly ?array $commands,
        public readonly ?array $commandSignatures = null,
    ) {
    }
}
