<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Mapper\IdentityMapAware;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SharedIdentityMap;
use Archetype\Mapper\SharedSnapshotMap;
use Archetype\Mapper\SnapshotAware;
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
        $mapper = new class implements SnapshotAware {
            public int $injections = 0;

            public function setSnapshotMap(SharedSnapshotMap $snapshotMap): void
            {
                ++$this->injections;
            }

            public function __invoke(): never
            {
                throw new \LogicException('Invoked the resolved mapper as a factory');
            }
        };
        $registry = new MapperRegistry(['Item' => static fn() => $mapper]);
        self::assertSame($mapper, $registry->getMapper('Item'));
        self::assertSame($mapper, $registry->getMapper('Item'));
        self::assertSame(1, $mapper->injections);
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

    public function testUnrelatedPrivateMethodDoesNotOptIntoIdentityMapInjection(): void
    {
        $mapper = new class {
            private function setIdentityMap(): void {}
        };
        $registry = new MapperRegistry(['Item' => $mapper]);
        self::assertSame($mapper, $registry->getMapper('Item'));
    }

    public function testInvalidFactoryResultCanBeRetriedWithoutRebuildingTheRegistry(): void
    {
        $calls = 0;
        $registry = new MapperRegistry(['Item' => static function () use (&$calls): ?object {
            return ++$calls === 1 ? null : new TestIdentityMapAwareMapper();
        }]);
        try {
            $registry->getMapper('Item');
            self::fail('Expected an invalid factory result');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Item', $error->getMessage());
        }

        $mapper = $registry->getMapper('Item');
        self::assertInstanceOf(TestIdentityMapAwareMapper::class, $mapper);
        self::assertSame($registry->getIdentityMap(), $mapper->identityMap);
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

    public function testSharedIdentityMapIsInjected(): void
    {
        $shared = new SharedIdentityMap();
        $mapper = new TestIdentityMapAwareMapper();
        $registry = new MapperRegistry(['Test' => $mapper], $shared);

        $resolved = $registry->getMapper('Test');

        $this->assertSame($mapper, $resolved);
        $this->assertSame($shared, $mapper->identityMap);
    }
}

final class TestIdentityMapAwareMapper implements IdentityMapAware
{
    public ?SharedIdentityMap $identityMap = null;

    public function setIdentityMap(SharedIdentityMap $identityMap): void
    {
        $this->identityMap = $identityMap;
    }
}
