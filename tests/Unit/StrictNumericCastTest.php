<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Runtime\ResultMapHelper;
use PHPUnit\Framework\TestCase;

final class StrictNumericCastTest extends TestCase
{
    public static function invalidNumbers(): iterable
    {
        yield 'int overflow by one' => ['int', substr((string)PHP_INT_MIN, 1)];
        yield 'int underflow by one' => ['int', substr((string)PHP_INT_MIN, 0, -1) . '9'];
        yield 'long integer' => ['int', str_repeat('9', 80)];
        yield 'integer terminator' => ['int', "123\n"];
        yield 'float beyond int range' => ['int', -(float)PHP_INT_MIN];
        yield 'float below int range' => ['int', (float)PHP_INT_MIN * 2];
        yield 'infinite integer' => ['int', INF];
        yield 'fraction' => ['int', -1.25];
        yield 'positive infinity' => ['float', INF];
        yield 'negative infinity' => ['float', -INF];
        yield 'not a number' => ['float', NAN];
        yield 'float overflow' => ['float', '1.25e500'];
        yield 'float underflow' => ['float', '-1.25E-500'];
        yield 'rounded integer string' => ['float', '9007199254740993'];
        if (PHP_INT_SIZE === 8) {
            yield 'rounded native integer' => ['float', PHP_INT_MAX];
        }
    }

    /** @dataProvider invalidNumbers */
    public function testLossyConversionFails(string $type, int|float|string $number): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Strict {$type} cast failed");
        ResultMapHelper::castValue($number, 'strict:' . $type);
    }

    public static function validNumbers(): iterable
    {
        yield 'int max' => ['int', (string)PHP_INT_MAX, PHP_INT_MAX];
        yield 'int min' => ['int', (string)PHP_INT_MIN, PHP_INT_MIN];
        yield 'float at integer minimum' => ['int', (float)PHP_INT_MIN, PHP_INT_MIN];
        yield 'integer float' => ['int', 42.0, 42];
        yield 'leading zeroes' => ['int', '-00042', -42];
        yield 'negative zero' => ['int', '-000', 0];
        yield 'decimal' => ['float', '0.1', 0.1];
        yield 'negative exponent' => ['float', '12.5e-3', 0.0125];
        yield 'zero exponent' => ['float', '-0.00E-500', -0.0];
        yield 'exact integer' => ['float', '009007199254740992', 9007199254740992.0];
        yield 'int min as float' => ['float', PHP_INT_MIN, (float)PHP_INT_MIN];
        yield 'negative integer' => ['float', '-0042', -42.0];
        yield 'positive sign' => ['float', '+17', 17.0];
    }

    /** @dataProvider validNumbers */
    public function testValidValueKeepsItsMagnitude(string $type, int|float|string $number, int|float $expected): void
    {
        self::assertSame($expected, ResultMapHelper::castValue($number, 'strict:' . $type));
    }
}
