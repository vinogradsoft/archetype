<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Mapper\ManagedMapper;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;

final class MapperRegistryIdentityMapTest extends TestCase
{
    public function testAggregateSortingKeepsKeysAndEqualPriorityOrder(): void
    {
        $registry = new MapperRegistry();
        $objects = [
            'unlisted' => new \stdClass(),
            'first' => new \ArrayObject(),
            5 => new \ArrayIterator(),
            'second' => new \ArrayObject(),
        ];
        self::assertSame($objects, $registry->sortForInsert($objects));
        self::assertSame($objects, $registry->sortForDelete($objects));
        $registry->setAggregateOrder([\ArrayIterator::class => -2, \ArrayObject::class => PHP_INT_MAX]);
        self::assertSame([5, 'first', 'second', 'unlisted'], array_keys($registry->sortForInsert($objects)));
        self::assertSame(['first', 'second', 5, 'unlisted'], array_keys($registry->sortForDelete($objects)));
    }

    public function testFactoryReturningCallableMapperIsResolvedOnce(): void
    {
        $calls = 0;
        $registry = new MapperRegistry(['Item' => static function (SessionContext $context) use (&$calls): object {
            ++$calls;
            return new TestManagedMapper($context);
        }]);
        self::assertSame(0, $calls);
        $mapper = $registry->getMapper('Item');
        self::assertSame($mapper, $registry->getMapper('Item'));
        self::assertSame(1, $calls);
        self::assertSame($registry->getIdentityMap(), $mapper->sessionContext()->identityMap);
        self::assertSame($registry->getSnapshotMap(), $mapper->sessionContext()->snapshotMap);
    }

    public function testDirectInvokableObjectIsTheMapperAndFirstClassCallableIsAFactory(): void
    {
        $invokable = new class {
            public function __invoke(): object
            {
                return new \stdClass();
            }
        };
        $registry = new MapperRegistry(['A' => $invokable, 'B' => $invokable(...)]);
        self::assertSame($invokable, $registry->getMapper('A'));
        self::assertInstanceOf(\stdClass::class, $registry->getMapper('B'));
    }

    public function testUnrelatedPrivateMethodDoesNotOptIntoSessionManagement(): void
    {
        $mapper = new class {
            private function sessionContext(): void {}
        };
        $registry = new MapperRegistry(['Item' => $mapper]);
        self::assertSame($mapper, $registry->getMapper('Item'));
    }

    public function testNamedAndArrayFactoriesReceiveTheRegistryContext(): void
    {
        $context = new SessionContext();
        $registry = new MapperRegistry([
            'Named' => TestManagedMapper::class . '::create',
            'Array' => [TestManagedMapper::class, 'create'],
        ], $context);
        foreach (['Named', 'Array'] as $class) {
            $mapper = $registry->getMapper($class);
            self::assertSame($context, $mapper->sessionContext());
            self::assertSame($mapper, $registry->getMapper($class));
        }
    }

    public function testInvalidFactoryResultCanBeRetriedWithoutRebuildingTheRegistry(): void
    {
        $calls = 0;
        $registry = new MapperRegistry(['Item' => static function (SessionContext $context) use (&$calls): ?object {
            return ++$calls === 1 ? null : new TestManagedMapper($context);
        }]);
        try {
            $registry->getMapper('Item');
            self::fail('Expected an invalid factory result');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Item', $error->getMessage());
        }

        $mapper = $registry->getMapper('Item');
        self::assertInstanceOf(TestManagedMapper::class, $mapper);
        self::assertSame($registry->getIdentityMap(), $mapper->sessionContext()->identityMap);
        self::assertSame(2, $calls);
    }

    public function testFactoryCycleIsRejectedAndDoesNotPoisonTheRegistry(): void
    {
        $calls = 0;
        $registry = new MapperRegistry([
            'A' => static function () use (&$registry, &$calls): object {
                return ++$calls === 1 ? $registry->getMapper('B') : new \stdClass();
            },
            'B' => static function () use (&$registry): object {
                return $registry->getMapper('A');
            },
        ]);
        try {
            $registry->getMapper('A');
            self::fail('Expected the dependency cycle to be detected');
        } catch (\LogicException $error) {
            self::assertStringContainsString('A -> B -> A', $error->getMessage());
        }

        self::assertSame(1, $calls);
        self::assertSame($registry->getMapper('A'), $registry->getMapper('B'));
    }

    public function testReadyMapperAndFactoriesCanExplicitlyShareAContextAcrossRegistries(): void
    {
        $context = new SessionContext();
        $mapper = new TestManagedMapper($context);
        $first = new MapperRegistry(['Test' => $mapper], $context);
        $second = new MapperRegistry([
            'Test' => static fn(SessionContext $owner) => new TestManagedMapper($owner),
        ], $context);
        self::assertSame($mapper, $first->getMapper('Test'));
        self::assertSame($context, $second->getMapper('Test')->sessionContext());
        self::assertSame($first->getIdentityMap(), $second->getIdentityMap());
        self::assertSame($first->getSnapshotMap(), $second->getSnapshotMap());
    }

    public function testReadyMapperCannotChooseTheRegistryContext(): void
    {
        $context = new SessionContext();
        $mapper = new TestManagedMapper($context);
        foreach ([[], [new SessionContext()]] as $arguments) {
            try {
                new MapperRegistry(['Item' => $mapper], ...$arguments);
                self::fail('A ready mapper from another session was registered.');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString(TestManagedMapper::class, $error->getMessage());
                self::assertStringContainsString('Pass the same context', $error->getMessage());
                self::assertSame($context, $mapper->sessionContext());
            }
        }
    }

    public function testForeignFactoryResultIsRejectedBeforeCachingAndCanBeRetried(): void
    {
        $foreign = new TestManagedMapper(new SessionContext());
        $calls = [];
        $registry = new MapperRegistry(['Item' => static function (SessionContext $context) use (&$calls, $foreign): object {
            $calls[] = $context;
            return count($calls) === 1 ? $foreign : new TestManagedMapper($context);
        }]);
        try {
            $registry->getMapper('Item');
            self::fail('The foreign mapper was accepted.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString(TestManagedMapper::class, $error->getMessage());
            self::assertStringContainsString('factory', $error->getMessage());
        }
        $resolved = $registry->getMapper('Item');
        self::assertSame($resolved, $registry->getMapper('Item'));
        self::assertSame([$resolved->sessionContext(), $resolved->sessionContext()], $calls);
        self::assertNotSame($resolved->sessionContext(), $foreign->sessionContext());
    }
}

final readonly class TestManagedMapper implements ManagedMapper
{
    public function __construct(private SessionContext $context) {}

    public static function create(SessionContext $context): self
    {
        return new self($context);
    }

    public function sessionContext(): SessionContext
    {
        return $this->context;
    }

    public function __invoke(): never
    {
        throw new \LogicException('Invoked the managed mapper as a factory');
    }
}
