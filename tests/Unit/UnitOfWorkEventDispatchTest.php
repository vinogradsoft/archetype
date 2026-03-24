<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\RetryPolicy;
use Archetype\Database\TransactionExecutor;
use Archetype\Event\EntityEventArgs;
use Archetype\Event\EventManager;
use Archetype\Event\Events;
use Archetype\Event\FlushEventArgs;
use Archetype\Event\PsrLifecycleEvent;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SharedIdentityMap;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapper\WriteGraphMapper;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

final class UnitOfWorkEventDispatchTest extends TestCase
{
    public function testFlushDispatchesLifecycleEventsInStableOrder(): void
    {
        $mapper = new UnitOfWorkEventMapper();
        $registry = new MapperRegistry([UnitOfWorkEventEntity::class => $mapper], new SharedIdentityMap());
        $tx = new UnitOfWorkEventTransactionExecutor();
        $events = new EventManager();
        $log = [];

        $this->registerLifecycleLoggers($events, $log);

        $uow = new UnitOfWork($registry, $tx, eventManager: $events);
        $insert = new UnitOfWorkEventEntity(null);
        $update = new UnitOfWorkEventEntity(10);
        $remove = new UnitOfWorkEventEntity(20);

        $uow->insert($insert);
        $uow->persist($update);
        $uow->remove($remove);
        $uow->flush();

        self::assertSame(
            [
                'preFlush',
                'onFlush',
                'preInsert:null',
                'preUpdate:10',
                'preRemove:20',
                'postInsert:null',
                'postUpdate:10',
                'postRemove:20',
                'postFlush',
            ],
            $log
        );
        self::assertSame([$insert], $mapper->inserted);
        self::assertSame([$update], $mapper->updated);
        self::assertSame([$remove], $mapper->removed);
        self::assertSame(['begin', 'commit'], $tx->events);
    }

    public function testFlushDoesNotDispatchPostEventsWhenFlushFails(): void
    {
        $mapper = new UnitOfWorkEventMapper(static function (): void {
            throw new \RuntimeException('write failed');
        });
        $registry = new MapperRegistry([UnitOfWorkEventEntity::class => $mapper], new SharedIdentityMap());
        $tx = new UnitOfWorkEventTransactionExecutor();
        $events = new EventManager();
        $log = [];
        $this->registerLifecycleLoggers($events, $log);

        $uow = new UnitOfWork($registry, $tx, eventManager: $events);
        $uow->persist(new UnitOfWorkEventEntity(30));

        $this->expectException(\RuntimeException::class);
        try {
            $uow->flush();
        } finally {
            self::assertSame(['preFlush', 'onFlush', 'preUpdate:30'], $log);
            self::assertSame(['begin', 'rollback'], $tx->events);
        }
    }

    public function testRetryDispatchesPreAndPostEventsOnlyOnce(): void
    {
        $mapper = new UnitOfWorkEventMapper(static function (int $updateCalls): void {
            if ($updateCalls === 1) {
                $ex = new \PDOException('deadlock', 0);
                $ex->errorInfo = ['40P01', null, 'deadlock'];
                throw $ex;
            }
        });
        $registry = new MapperRegistry([UnitOfWorkEventEntity::class => $mapper], new SharedIdentityMap());
        $tx = new UnitOfWorkEventTransactionExecutor();
        $events = new EventManager();
        $counts = [
            Events::PRE_UPDATE => 0,
            Events::POST_UPDATE => 0,
            Events::POST_FLUSH => 0,
        ];

        $events->addEventListener(Events::PRE_UPDATE, static function (EntityEventArgs $args) use (&$counts): void {
            self::assertInstanceOf(UnitOfWorkEventEntity::class, $args->getEntity());
            $counts[Events::PRE_UPDATE]++;
        });
        $events->addEventListener(Events::POST_UPDATE, static function (EntityEventArgs $args) use (&$counts): void {
            self::assertInstanceOf(UnitOfWorkEventEntity::class, $args->getEntity());
            $counts[Events::POST_UPDATE]++;
        });
        $events->addEventListener(Events::POST_FLUSH, static function (FlushEventArgs $args) use (&$counts): void {
            self::assertSame(1, $args->getUpdateCount());
            $counts[Events::POST_FLUSH]++;
        });

        $uow = new UnitOfWork(
            $registry,
            $tx,
            retryPolicy: RetryPolicy::forDeadlocks(maxRetries: 1, baseDelayMs: 0, maxDelayMs: 0, jitter: 0.0),
            eventManager: $events
        );
        $uow->persist(new UnitOfWorkEventEntity(40));
        $uow->flush();

        self::assertSame(2, $mapper->updateCalls);
        self::assertSame(['begin', 'rollback', 'begin', 'commit'], $tx->events);
        self::assertSame(1, $counts[Events::PRE_UPDATE]);
        self::assertSame(1, $counts[Events::POST_UPDATE]);
        self::assertSame(1, $counts[Events::POST_FLUSH]);
    }

    public function testFlushDispatchesPsrEventsWithoutLocalListeners(): void
    {
        $mapper = new UnitOfWorkEventMapper();
        $registry = new MapperRegistry([UnitOfWorkEventEntity::class => $mapper], new SharedIdentityMap());
        $tx = new UnitOfWorkEventTransactionExecutor();
        $psrSpy = new UnitOfWorkEventPsrDispatcherSpy();
        $events = new EventManager($psrSpy);

        $uow = new UnitOfWork($registry, $tx, eventManager: $events);
        $uow->insert(new UnitOfWorkEventEntity(null));
        $uow->persist(new UnitOfWorkEventEntity(10));
        $uow->remove(new UnitOfWorkEventEntity(20));
        $uow->flush();

        $names = array_map(
            static fn (PsrLifecycleEvent $e): string => $e->getName(),
            $psrSpy->events
        );

        self::assertSame(
            [
                'preFlush',
                'onFlush',
                'preInsert',
                'preUpdate',
                'preRemove',
                'postInsert',
                'postUpdate',
                'postRemove',
                'postFlush',
            ],
            $names
        );
    }

    /**
     * @param list<string> $log
     */
    private function registerLifecycleLoggers(EventManager $events, array &$log): void
    {
        foreach ([
            Events::PRE_FLUSH,
            Events::ON_FLUSH,
            Events::PRE_INSERT,
            Events::PRE_UPDATE,
            Events::PRE_REMOVE,
            Events::POST_INSERT,
            Events::POST_UPDATE,
            Events::POST_REMOVE,
            Events::POST_FLUSH,
        ] as $eventName) {
            $events->addEventListener($eventName, static function (object $args) use (&$log, $eventName): void {
                if ($args instanceof EntityEventArgs) {
                    $entity = $args->getEntity();
                    $id = $entity instanceof UnitOfWorkEventEntity
                        ? ($entity->getId() === null ? 'null' : (string)$entity->getId())
                        : 'unknown';
                    $log[] = $eventName . ':' . $id;
                    return;
                }
                $log[] = $eventName;
            });
        }
    }
}

final class UnitOfWorkEventEntity
{
    public function __construct(private ?int $id)
    {
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}

final class UnitOfWorkEventMapper implements WriteGraphMapper
{
    /** @var object[] */
    public array $inserted = [];
    /** @var object[] */
    public array $updated = [];
    /** @var object[] */
    public array $removed = [];
    public int $updateCalls = 0;

    /** @var \Closure(int):void */
    private \Closure $onUpdate;

    public function __construct(?callable $onUpdate = null)
    {
        $this->onUpdate = $onUpdate instanceof \Closure
            ? $onUpdate
            : \Closure::fromCallable($onUpdate ?? static function (int $_): void {
            });
    }

    public function insertGraph(object $entity): void
    {
        $this->inserted[] = $entity;
    }

    public function updateGraph(object $entity, ?array $fields = null): void
    {
        $this->updateCalls++;
        ($this->onUpdate)($this->updateCalls);
        $this->updated[] = $entity;
    }

    public function deleteGraph(object $entity): void
    {
        $this->removed[] = $entity;
    }

    public function removeOrphans(string $relation, iterable $items): void
    {
    }

    public function removeOrphansByOwner(string $relation, object $owner): void
    {
    }

    public function extractId(object $entity): mixed
    {
        return $entity instanceof UnitOfWorkEventEntity ? $entity->getId() : null;
    }

    public function identityType(object $entity): string
    {
        return UnitOfWorkEventEntity::class;
    }

    public function persistMissingIdPolicy(object $entity): string
    {
        return 'insert';
    }

    public function snapshotEntity(object $entity): array
    {
        if ($entity instanceof UnitOfWorkEventEntity) {
            return ['id' => $entity->getId()];
        }
        return [];
    }

    public function supportsFieldUpdate(object $entity): bool
    {
        return true;
    }

    public function updateFieldsAllowlist(object $entity): ?array
    {
        return null;
    }
}

final class UnitOfWorkEventTransactionExecutor implements TransactionExecutor
{
    /** @var string[] */
    public array $events = [];
    private int $level = 0;

    public function beginTransaction(): bool
    {
        $this->events[] = 'begin';
        $this->level++;
        return true;
    }

    public function commit(): bool
    {
        $this->events[] = 'commit';
        $this->level = max(0, $this->level - 1);
        return true;
    }

    public function rollBack(): bool
    {
        $this->events[] = 'rollback';
        $this->level = max(0, $this->level - 1);
        return true;
    }

    public function getName(): string
    {
        return 'test';
    }

    public function getLevel(): int
    {
        return $this->level;
    }
}

final class UnitOfWorkEventPsrDispatcherSpy implements EventDispatcherInterface
{
    /** @var PsrLifecycleEvent[] */
    public array $events = [];

    public function dispatch(object $event): object
    {
        assert($event instanceof PsrLifecycleEvent);
        $this->events[] = $event;
        return $event;
    }
}
