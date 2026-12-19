<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

/**
 * Normalized SELECT options, including inherited policies.
 * @phpstan-import-type LockMode from StatementIr
 * @phpstan-import-type LockWait from StatementIr
 */
final readonly class SelectOptionsIr
{
    /**
     * @param LockMode|null $lockMode
     * @param LockWait|null $lockWait
     * @param StatementIr::RESULT_CACHE_MODE_* $resultCacheMode
     * @param list<string> $globalFilters
     * @param list<string> $globalFilterParams
     */
    public function __construct(
        public ?string $resultType = null,
        public ?string $criteriaId = null,
        public ?string $projectionId = null,
        public ?string $paginationId = null,
        public bool $stream = false,
        public bool $readOnly = false,
        public bool $noIdentity = false,
        public ?string $lockMode = null,
        public ?string $lockWait = null,
        public ?int $resultCacheTtl = null,
        public ?string $resultCacheRegion = null,
        public string $resultCacheMode = StatementIr::RESULT_CACHE_MODE_NORMAL,
        public ?string $softDeleteColumn = null,
        public ?string $withDeletedParam = null,
        public ?string $policyScopeParam = null,
        public array $globalFilters = [],
        public array $globalFilterParams = [],
    ) {}
}
