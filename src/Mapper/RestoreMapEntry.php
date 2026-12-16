<?php
declare(strict_types=1);

namespace Archetype\Mapper;

/**
 * @internal One rollback action in transaction order. Entries share the map's restore function.
 * @template T
 */
final readonly class RestoreMapEntry
{
    /**
     * @param \Closure(string, T|null, int):void $restore
     * @param T|null $previous
     */
    public function __construct(
        private \Closure $restore,
        private string $id,
        private mixed $previous,
        private int $generation,
    ) {
    }

    public function __invoke(): void
    {
        ($this->restore)($this->id, $this->previous, $this->generation);
    }
}
