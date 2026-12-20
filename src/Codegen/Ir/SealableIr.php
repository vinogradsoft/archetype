<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

/** @internal A draft can be assembled across sources. Full compilation seals the draft even when linking fails. */
trait SealableIr
{
    private bool $sealed = false;

    public function isSealed(): bool
    {
        return $this->sealed;
    }

    /** @internal */
    public function seal(): void
    {
        $this->sealed = true;
    }

    private function assertMutable(): void
    {
        if ($this->sealed) {
            throw new \LogicException(static::class . ' is sealed. Build a new mapping to change it.');
        }
    }
}
