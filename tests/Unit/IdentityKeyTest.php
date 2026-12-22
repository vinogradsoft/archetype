<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Mapper\IdentityKey;
use PHPUnit\Framework\TestCase;

final class IdentityKeyTest extends TestCase
{
    public function testSingleComponentUsesTheScalarKey(): void
    {
        foreach ([1, -1, '0', '001', 'a:b'] as $value) {
            self::assertSame((string)$value, IdentityKey::encode($value));
            self::assertSame((string)$value, IdentityKey::encode(['id' => $value]));
        }
    }

    public function testIncompleteKeyNeverIdentifiesAManagedObject(): void
    {
        self::assertNull(IdentityKey::encode([]));
        foreach ([null, '', 0] as $missing) {
            self::assertNull(IdentityKey::encode($missing));
            self::assertNull(IdentityKey::encode([$missing]));
            self::assertNull(IdentityKey::encode([$missing, 1]));
            self::assertNull(IdentityKey::encode([1, $missing]));
        }
    }

    public function testCompositeKeysPreserveByteLengthsAndMappingOrder(): void
    {
        self::assertSame('1:21:1', IdentityKey::encode(['warehouse' => 2, 'sku' => 1]));
        self::assertSame('1:11:2', IdentityKey::encode(['sku' => 1, 'warehouse' => 2]));
        self::assertSame('3:a:b1:c', IdentityKey::encode(['a:b', 'c']));
        self::assertSame('1:a3:b:c', IdentityKey::encode(['a', 'b:c']));
        self::assertSame("3:Я\0" . '1:0', IdentityKey::encode(["Я\0", '0']));
    }
}
