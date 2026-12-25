<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\ResultMapIr;

/** @internal Read keys from each batch item, optionally fetching the previous values. */
final readonly class BatchEvictionPlan
{
    /**
     * @param string[] $order
     * @param string[] $unchanged Components carried over from the same item's previous key.
     */
    public function __construct(
        public string $relationId,
        public ResultMapIr $map,
        public array $order,
        public string $batchParam,
        public string $mutationType,
        public BatchEmissionPath $path,
        public ?CurrentKeyPlan $current,
        public ?LookupOldKeyPlan $lookup,
        public array $unchanged,
    ) {}

    /** A current value alone cannot establish that an existing row had no owner. */
    public function requiresCurrentOwner(): bool
    {
        return $this->lookup === null && $this->mutationType !== 'insert_batch';
    }
}
