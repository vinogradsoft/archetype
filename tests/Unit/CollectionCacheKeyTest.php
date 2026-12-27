<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cache\CollectionCacheKey;
use PHPUnit\Framework\TestCase;

/** @group security */
final class CollectionCacheKeyTest extends TestCase
{
    public function testKeyPreservesRelationNamesOrderBoundariesAndScalarTypes(): void
    {
        $keys = [];
        foreach ([0, '0', false, '', null, 0.0, -0.0, 1, '1', '01', true, 1.0, [1, \PDO::PARAM_INT]] as $value) {
            $key = CollectionCacheKey::encode('posts', ['key' => $value]);
            self::assertMatchesRegularExpression('/^c3:[a-f0-9]{32}$/D', $key);
            $keys[] = $key;
        }
        $keys[] = CollectionCacheKey::encode('posts', ['id' => 1]);
        $keys[] = CollectionCacheKey::encode('comments', ['key' => 1]);
        $keys[] = CollectionCacheKey::encode('posts', ['a' => "b\0c", 'd' => 'e']);
        $keys[] = CollectionCacheKey::encode('posts', ['a' => 'b', 'd' => "c\0e"]);
        $keys[] = CollectionCacheKey::encode('posts', ['d' => "c\0e", 'a' => 'b']);
        self::assertSame($keys, array_unique($keys));
    }

    public function testFloatBytesAndPositionsSurvivePrecisionChanges(): void
    {
        $encode = static fn(float $a, float $b) => CollectionCacheKey::encode('prices', [
            'tenant' => $a, 'amount' => [$b, 'string'], 'currency' => 'EUR',
        ]);
        $original = ini_set('serialize_precision', '3');
        try {
            $key = $encode(1.23451, 1.23452);
            self::assertNotNull($key);
            self::assertNotSame($key, $encode(1.23452, 1.23451));
            self::assertNotSame($key, $encode(1.23451, 1.23451));
            ini_set('serialize_precision', '-1');
            self::assertSame($key, $encode(1.23451, 1.23452));
        } finally {
            ini_set('serialize_precision', $original);
        }
    }

    public function testOpaqueAndRecursiveArgumentsAreRejectedBeforeSerialization(): void
    {
        $object = new class {
            public function __serialize(): array
            {
                throw new \LogicException('Cannot serialize a driver binding');
            }
        };
        $closed = fopen('php://memory', 'r');
        fclose($closed);
        $cycle = [];
        $cycle[] = &$cycle;
        foreach ([$closed, $object, static fn() => 1, [$object], $cycle, [[[1]]]] as $value) {
            self::assertNull(CollectionCacheKey::encode('posts', ['owner' => $value]));
        }
    }

    public function testOnlyDeclaredLoaderConversionsCanIdentifyTheSameKey(): void
    {
        $types = ['id' => 'int', 'slot' => 'string', 'flag' => 'bool'];
        $encode = static fn($id, $slot, $flag) =>
            CollectionCacheKey::encode('posts', compact('id', 'slot', 'flag'), $types);
        foreach ([[1], [1, 'nope'], [1, 999], [[1], 'int'], ['value' => 1, 'type' => 'int']] as $pair) {
            self::assertNull(CollectionCacheKey::encode('posts', ['id' => $pair]));
        }
        $key = $encode(2, '3', false);
        self::assertNotNull($key);
        self::assertSame($key, $encode('2', 3, '0'));
        self::assertNotSame($key, $encode(2, '03', 0));
        self::assertNull($encode('02', 3, false));
        self::assertNull($encode(PHP_INT_MAX . '0', 3, 0));
        self::assertNull($encode(2, 3, 'false'));
        self::assertNull($encode(2, new \stdClass(), true));
    }
}
