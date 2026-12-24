<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Mapper\IdentityKey;
use PHPUnit\Framework\TestCase;

final class IdentityKeyTest extends TestCase
{
    public static function invalidComponents(): iterable
    {
        foreach ([true, false, 1.0, 0.0, 1.25, new \stdClass(), STDIN] as $value) {
            yield [$value];
            yield [[$value]];
            yield [[2, $value]];
        }
        yield [[[1, 2]]];
        yield [[1, [2]]];
    }

    /** @dataProvider invalidComponents */
    public function testInvalidComponentCannotAliasAnExistingKey(mixed $id): void
    {
        $this->expectException(\UnexpectedValueException::class);
        IdentityKey::encode($id);
    }

    public function testValueObjectBelongsToTheDomainAndCannotBeARawColumn(): void
    {
        $id = new class implements \Stringable {
            public function __toString(): string { return '0042'; }
        };
        self::assertSame('0042', IdentityKey::encode($id));
        self::assertSame('0042', IdentityKey::component($id));
        self::assertSame('0042', IdentityKey::encode([$id]));
        self::assertSame('0042', IdentityKey::column('0042'));
        self::assertSame('1:14:0042', IdentityKey::encode([1, $id]));
        self::assertSame('1:14:0042', MapperHelper::buildKey(['a' => '1', 'b' => '0042'], ['a', 'b'], ''));
        $this->expectException(\UnexpectedValueException::class);
        MapperHelper::buildKey(['a' => 1, 'b' => $id], ['a', 'b'], '');
    }

    public function testInvalidKeyReportsOnlyTheType(): void
    {
        self::assertSame('1', IdentityKey::column(1, strict: false));
        self::assertSame('001', IdentityKey::column('001', strict: false));
        self::assertNull(IdentityKey::column(1.0, strict: false));
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Expected an integer or string identity component, got float');
        IdentityKey::column(123.4);
    }

    public function testSingleComponentUsesTheScalarKey(): void
    {
        foreach ([1, -1, '0', '001'] as $value) {
            self::assertSame((string)$value, IdentityKey::encode($value));
            self::assertSame((string)$value, IdentityKey::encode(['id' => $value]));
        }
    }

    /** @group security */
    public function testScalarAndCompositeKeysUseDisjointEncodings(): void
    {
        $composite = IdentityKey::encode(['a:b', "c\0"]);
        self::assertSame("3:a:b2:c\0", $composite);
        $id = new class implements \Stringable {
            public function __toString(): string { return 'a:b'; }
        };
        self::assertSame(':a:b', IdentityKey::component($id));
        self::assertSame($composite, IdentityKey::encode([$id, "c\0"]));
        foreach ([$composite, ':' . $composite, 'a:b', ':'] as $scalar) {
            $key = IdentityKey::encode($scalar);
            self::assertSame(':' . $scalar, $key);
            self::assertNotSame($composite, $key);
            self::assertSame($key, IdentityKey::column($scalar));
            self::assertSame($key, IdentityKey::encode([$scalar]));
            self::assertSame($key, MapperHelper::buildKey(['id' => $scalar], ['id'], ''));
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
