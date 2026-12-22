<?php
declare(strict_types=1);

namespace Archetype\Event;

use Psr\EventDispatcher\EventDispatcherInterface;

final class EventManager
{
    /**
     * @var array<string, list<callable|object>>
     */
    private array $listeners = [];
    private ?EventDispatcherInterface $psrEventDispatcher = null;

    public function __construct(?EventDispatcherInterface $psrEventDispatcher = null)
    {
        $this->psrEventDispatcher = $psrEventDispatcher;
    }

    public function setPsrEventDispatcher(?EventDispatcherInterface $psrEventDispatcher): void
    {
        $this->psrEventDispatcher = $psrEventDispatcher;
    }

    public function getPsrEventDispatcher(): ?EventDispatcherInterface
    {
        return $this->psrEventDispatcher;
    }

    /**
     * @param string|list<string> $eventNames
     */
    public function addEventListener(string|array $eventNames, callable|object $listener): void
    {
        foreach ($this->normalizeEventNames($eventNames) as $eventName) {
            $this->listeners[$eventName][] = $listener;
        }
    }

    /**
     * @param string|list<string> $eventNames
     */
    public function removeEventListener(string|array $eventNames, callable|object $listener): void
    {
        foreach ($this->normalizeEventNames($eventNames) as $eventName) {
            $existing = $this->listeners[$eventName] ?? [];
            if ($existing === []) {
                continue;
            }

            $filtered = array_values(array_filter(
                $existing,
                static fn (callable|object $registered): bool => $registered !== $listener
            ));

            if ($filtered === []) {
                unset($this->listeners[$eventName]);
                continue;
            }

            $this->listeners[$eventName] = $filtered;
        }
    }

    public function addEventSubscriber(EventSubscriber $subscriber): void
    {
        $this->addEventListener($subscriber->getSubscribedEvents(), $subscriber);
    }

    public function removeEventSubscriber(EventSubscriber $subscriber): void
    {
        $this->removeEventListener($subscriber->getSubscribedEvents(), $subscriber);
    }

    public function hasListeners(string $eventName): bool
    {
        return ($this->listeners[$eventName] ?? []) !== [];
    }

    public function shouldDispatch(string $eventName): bool
    {
        return ($this->listeners[$eventName] ?? []) !== []
            || $this->psrEventDispatcher !== null;
    }

    public function dispatchEvent(string $eventName, object $eventArgs): void
    {
        $listeners = $this->listeners[$eventName] ?? [];
        foreach ($listeners as $listener) {
            $this->invokeListener($eventName, $listener, $eventArgs);
        }

        $psrDispatcher = $this->psrEventDispatcher;
        if ($psrDispatcher !== null) {
            $psrDispatcher->dispatch(new PsrLifecycleEvent($eventName, $eventArgs));
        }
    }

    private function invokeListener(string $eventName, callable|object $listener, object $eventArgs): void
    {
        if (is_object($listener)) {
            $method = [$listener, $eventName];
            if (is_callable($method)) {
                $method($eventArgs);
                return;
            }
        }

        if (is_callable($listener)) {
            $listener($eventArgs);
            return;
        }

        throw new \RuntimeException("Listener for event '{$eventName}' is not callable.");
    }

    /**
     * @param string|list<mixed> $eventNames
     * @return list<string>
     */
    private function normalizeEventNames(string|array $eventNames): array
    {
        $items = is_string($eventNames) ? [$eventNames] : $eventNames;
        $normalized = [];

        foreach ($items as $name) {
            if (!is_string($name) || $name === '') {
                throw new \InvalidArgumentException('Event name must be a non-empty string.');
            }
            if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name) !== 1) {
                throw new \InvalidArgumentException("Invalid event name: {$name}");
            }
            $normalized[] = $name;
        }

        return $normalized;
    }
}
