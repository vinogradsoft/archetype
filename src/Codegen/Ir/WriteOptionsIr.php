<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

/** @internal Options shared by INSERT, UPDATE and DELETE. */
final readonly class WriteOptionsIr
{
    /** @param list<string> $cacheEvictRegions */
    public function __construct(
        public ?string $writeMapId = null,
        public ?string $writeParam = null,
        public ?string $bulkParam = null,
        public bool $cacheEvict = true,
        public array $cacheEvictRegions = [],
        public ?string $auditActorParam = null,
    ) {
        if ($writeParam !== null && $writeMapId === null) {
            throw new \InvalidArgumentException('writeParam requires writeMap');
        }
        if (!$cacheEvict && $cacheEvictRegions !== []) {
            throw new \InvalidArgumentException('cacheEvictRegions requires cacheEvict="true"');
        }
    }

    public function withWriteParam(string $name): self
    {
        return new self(
            $this->writeMapId, $name, $this->bulkParam, $this->cacheEvict, $this->cacheEvictRegions, $this->auditActorParam,
        );
    }
}
