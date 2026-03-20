<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

final class RelationSelect
{
    /**
     * @param array<string, string>|null $keyProperties
     * @param array<string, string>|null $paramMap
     * @param string[]|null $paramOrder
     */
    public function __construct(
        public readonly int $id,
        public readonly string $kind,
        public readonly string $property,
        public readonly string $parentType,
        public readonly ?string $parentAssignAccess,
        public readonly string $selectId,
        public readonly ?string $batchSelectId,
        public readonly ?string $batchParam,
        public readonly ?string $column,
        public readonly string $prefix,
        public readonly bool $batch,
        public readonly ?string $collectionClass,
        public readonly ?string $backref,
        public readonly ?string $backrefAssignAccess,
        public readonly bool $lazy,
        public readonly ?string $lazyClass,
        public readonly string $loaderMethod,
        public readonly ?string $keyProperty,
        public readonly ?array $keyProperties,
        public readonly ?array $paramMap,
        public readonly ?array $paramOrder,
        public readonly ?int $batchChunk,
        public readonly ?string $cacheUsage,
        public readonly ?string $cacheRegion
    ) {}
}
