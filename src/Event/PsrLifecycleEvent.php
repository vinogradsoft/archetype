<?php
declare(strict_types=1);

namespace Archetype\Event;

final class PsrLifecycleEvent
{
    public function __construct(
        private readonly string $name,
        private readonly object $args
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getArgs(): object
    {
        return $this->args;
    }
}
