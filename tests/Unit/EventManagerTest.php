<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Event\EntityEventArgs;
use Archetype\Event\EventManager;
use Archetype\Event\EventSubscriber;
use Archetype\Event\Events;
use Archetype\Event\PsrLifecycleEvent;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Test\Support\RecordingTransactionExecutor;

final class EventManagerTest extends TestCase
{
    public function testNamedMethodWinsOverInvocationForAnInvokableListener(): void
    {
        $events = new EventManager();
        $listener = new class {
            public array $calls = [];
            public function changed(object $args): void { $this->calls[] = ['method', $args]; }
            public function __invoke(object $args): void { $this->calls[] = ['invoke', $args]; }
        };
        $args = new \stdClass();
        $events->addEventListener(['changed', 'other'], $listener);
        $events->dispatchEvent('changed', $args);
        $events->dispatchEvent('other', $args);
        self::assertSame([['method', $args], ['invoke', $args]], $listener->calls);
    }

    public function testRejectsNonStringNamesInAListenerList(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Event name must be a non-empty string.');

        (new EventManager())->addEventListener([Events::POST_REMOVE, 7], static function (): void {});
    }

    public function testDispatchesObjectListenerMethodByEventName(): void
    {
        $events = new EventManager();
        $listener = new EventManagerObjectListener();
        $events->addEventListener(Events::PRE_INSERT, $listener);

        $entity = new EventManagerDummyEntity(1);
        $events->dispatchEvent(
            Events::PRE_INSERT,
            new EntityEventArgs($this->makeUnitOfWork(), $entity)
        );

        self::assertSame([$entity], $listener->received);
    }

    public function testDispatchesCallableListener(): void
    {
        $events = new EventManager();
        $called = 0;
        $events->addEventListener(Events::POST_REMOVE, static function (EntityEventArgs $args) use (&$called): void {
            $called++;
            self::assertInstanceOf(EventManagerDummyEntity::class, $args->getEntity());
        });

        $events->dispatchEvent(
            Events::POST_REMOVE,
            new EntityEventArgs($this->makeUnitOfWork(), new EventManagerDummyEntity(2))
        );

        self::assertSame(1, $called);
    }

    public function testDispatchesSubscriberAndCanRemoveIt(): void
    {
        $events = new EventManager();
        $subscriber = new EventManagerSubscriber();
        $entity = new EventManagerDummyEntity(3);

        $events->addEventSubscriber($subscriber);
        self::assertTrue($events->hasListeners(Events::POST_UPDATE));

        $events->dispatchEvent(
            Events::POST_UPDATE,
            new EntityEventArgs($this->makeUnitOfWork(), $entity)
        );

        self::assertSame([$entity], $subscriber->updated);

        $events->removeEventSubscriber($subscriber);
        self::assertFalse($events->hasListeners(Events::POST_UPDATE));
    }

    public function testRejectsInvalidEventName(): void
    {
        $events = new EventManager();

        $this->expectException(\InvalidArgumentException::class);
        $events->addEventListener('bad-name', static function (): void {
        });
    }

    public function testShouldDispatchReturnsFalseWithoutListenersOrPsr(): void
    {
        $events = new EventManager();
        self::assertFalse($events->shouldDispatch(Events::PRE_INSERT));
    }

    public function testShouldDispatchReturnsTrueWithLocalListener(): void
    {
        $events = new EventManager();
        $events->addEventListener(Events::PRE_INSERT, static function (): void {});
        self::assertTrue($events->shouldDispatch(Events::PRE_INSERT));
        self::assertFalse($events->shouldDispatch(Events::POST_INSERT));
    }

    public function testShouldDispatchReturnsTrueWithPsrOnly(): void
    {
        $events = new EventManager(new EventManagerPsrDispatcherSpy());
        self::assertTrue($events->shouldDispatch(Events::PRE_INSERT));
        self::assertTrue($events->shouldDispatch(Events::POST_FLUSH));
    }

    public function testShouldDispatchReturnsTrueWithBoth(): void
    {
        $events = new EventManager(new EventManagerPsrDispatcherSpy());
        $events->addEventListener(Events::PRE_INSERT, static function (): void {});
        self::assertTrue($events->shouldDispatch(Events::PRE_INSERT));
        self::assertTrue($events->shouldDispatch(Events::POST_FLUSH));
    }

    public function testDispatchesPsrLifecycleEventWhenBridgeConfigured(): void
    {
        $psrDispatcher = new EventManagerPsrDispatcherSpy();
        $events = new EventManager($psrDispatcher);
        $args = new EntityEventArgs($this->makeUnitOfWork(), new EventManagerDummyEntity(4));

        $events->dispatchEvent(Events::PRE_UPDATE, $args);

        self::assertCount(1, $psrDispatcher->events);
        $event = $psrDispatcher->events[0];
        self::assertInstanceOf(PsrLifecycleEvent::class, $event);
        self::assertSame(Events::PRE_UPDATE, $event->getName());
        self::assertSame($args, $event->getArgs());
    }

    private function makeUnitOfWork(): UnitOfWork
    {
        $registry = new MapperRegistry();
        return new UnitOfWork($registry, new RecordingTransactionExecutor());
    }
}

final class EventManagerDummyEntity
{
    public function __construct(private int $id)
    {
    }

    public function getId(): int
    {
        return $this->id;
    }
}

final class EventManagerObjectListener
{
    /** @var object[] */
    public array $received = [];

    public function preInsert(EntityEventArgs $args): void
    {
        $this->received[] = $args->getEntity();
    }
}

final class EventManagerSubscriber implements EventSubscriber
{
    /** @var object[] */
    public array $updated = [];

    public function getSubscribedEvents(): array
    {
        return [Events::POST_UPDATE];
    }

    public function postUpdate(EntityEventArgs $args): void
    {
        $this->updated[] = $args->getEntity();
    }
}

final class EventManagerPsrDispatcherSpy implements EventDispatcherInterface
{
    /** @var object[] */
    public array $events = [];

    public function dispatch(object $event): object
    {
        $this->events[] = $event;
        return $event;
    }
}
