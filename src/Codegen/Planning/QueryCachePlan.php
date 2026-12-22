<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\SelectOptionsIr;

/** @internal A get-only read never writes a cache entry, even after a miss. */
final readonly class QueryCachePlan
{
    public bool $read;
    public ?int $writeTtl;

    /** @param SelectOptionsIr::RESULT_CACHE_MODE_* $mode */
    public function __construct(
        public string $mode,
        public int $ttl,
        public ?string $region,
    ) {
        [$this->read, $this->writeTtl] = match ($mode) {
            SelectOptionsIr::RESULT_CACHE_MODE_NORMAL => [true, $ttl],
            SelectOptionsIr::RESULT_CACHE_MODE_GET => [true, null],
            SelectOptionsIr::RESULT_CACHE_MODE_PUT, SelectOptionsIr::RESULT_CACHE_MODE_REFRESH => [false, $ttl],
        };
    }
}
