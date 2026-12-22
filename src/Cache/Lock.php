<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class Lock
{
    public function __construct(
        private readonly string $value,
        private readonly int $lifetime = 0
    ) {
        if ($this->lifetime < 0) {
            throw new \RuntimeException('Lock lifetime must be >= 0.');
        }
    }

    public function getValue(): string
    {
        return $this->value;
    }

    /** @internal External stores prefix the lock owner with the original region version. */
    public function regionVersion(): ?string
    {
        $end = strpos($this->value, ':');
        return $end === false || $end === 0 ? null : substr($this->value, 0, $end);
    }

    public function getLifetime(): int
    {
        return $this->lifetime;
    }
}
