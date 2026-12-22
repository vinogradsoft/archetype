<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

/**
 * Normalized SELECT options, including inherited policies.
 * @phpstan-type LockMode self::LOCK_UPDATE|self::LOCK_SHARE
 * @phpstan-type LockWait self::LOCK_WAIT_NOWAIT|self::LOCK_WAIT_SKIP_LOCKED
 */
final readonly class SelectOptionsIr
{
    public const string LOCK_UPDATE = 'update';
    public const string LOCK_SHARE = 'share';
    public const string LOCK_WAIT_NOWAIT = 'nowait';
    public const string LOCK_WAIT_SKIP_LOCKED = 'skip_locked';
    public const string RESULT_CACHE_MODE_NORMAL = 'normal';
    public const string RESULT_CACHE_MODE_GET = 'get';
    public const string RESULT_CACHE_MODE_PUT = 'put';
    public const string RESULT_CACHE_MODE_REFRESH = 'refresh';

    /**
     * @param LockMode|null $lockMode
     * @param LockWait|null $lockWait
     * @param self::RESULT_CACHE_MODE_* $resultCacheMode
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
        public string $resultCacheMode = self::RESULT_CACHE_MODE_NORMAL,
        public ?string $softDeleteColumn = null,
        public ?string $withDeletedParam = null,
        public ?string $policyScopeParam = null,
        public array $globalFilters = [],
        public array $globalFilterParams = [],
        public ?string $lookup = null,
    ) {}

    /** @return array{criteria?:string, projection?:string, pagination?:string} Generated class names by role. */
    public function modifiers(): array
    {
        $ids = [];
        if ($this->criteriaId !== null) {
            $ids['criteria'] = $this->criteriaId;
        }
        if ($this->projectionId !== null) {
            $ids['projection'] = $this->projectionId;
        }
        if ($this->paginationId !== null) {
            $ids['pagination'] = $this->paginationId;
        }
        return $ids;
    }

    public function hasRuntimeOptions(): bool
    {
        return $this->withDeletedParam !== null || $this->policyScopeParam !== null
            || $this->lockMode !== null || $this->modifiers() !== [];
    }
}
