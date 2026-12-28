<?php
declare(strict_types=1);

namespace Archetype\Cache;

/** @internal A query region reservation lasts as long as its completion callback. */
final class ArrayQueryInvalidation
{
    /** @param \Closure(bool):void $release */
    public function __construct(private ?\Closure $release) {}

    public function finish(bool $committed): void
    {
        $release = $this->release;
        $this->release = null;
        $release?->__invoke($committed);
    }

    public function __destruct()
    {
        try {
            // An unconfirmed rollback discards both hooks. The write may have committed.
            $this->release?->__invoke(true);
        } catch (\Throwable) {
            // The old revision is already gone. Cleanup must not mask a transaction failure.
        }
    }
}
