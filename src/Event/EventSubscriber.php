<?php
declare(strict_types=1);

namespace Archetype\Event;

interface EventSubscriber
{
    /**
     * @return list<string>
     */
    public function getSubscribedEvents(): array;
}
