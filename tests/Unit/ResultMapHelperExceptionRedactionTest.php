<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Runtime\ResultMapHelper;
use Archetype\Codegen\Types\ExampleTypes\UserStatus;
use PHPUnit\Framework\TestCase;

enum NumericStatus: int
{
    case Active = 1;

    public static function parse(string $value): self
    {
        throw new \ValueError('Application status check');
    }
}

enum CustomStatus
{
    case Active;

    public static function from(string $value): self
    {
        throw new \ValueError('Application status check');
    }
}

/** @group security */
final class ResultMapHelperExceptionRedactionTest extends TestCase
{
    public static function enumCasts(): iterable
    {
        yield 'implicit' => ['enum:' . UserStatus::class, UserStatus::class, 'private-status', 'active', UserStatus::Active];
        yield 'explicit' => ['enum:\\' . UserStatus::class . '::FrOm', UserStatus::class, 'private-status', 'active', UserStatus::Active];
        yield 'integer' => ['enum:' . NumericStatus::class, NumericStatus::class, 91827364, 1, NumericStatus::Active];
        yield 'class method' => ['class:' . NumericStatus::class . '::from', NumericStatus::class, 91827364, 1, NumericStatus::Active];
    }

    /** @dataProvider enumCasts */
    public function testInvalidBackingValueIsNotExposed(
        string $cast,
        string $enum,
        string|int $invalid,
        string|int $valid,
        \BackedEnum $expected,
    ): void {
        self::assertSame($expected, ResultMapHelper::castValue($valid, $cast));
        try {
            ResultMapHelper::castValue($invalid, $cast);
            self::fail('Expected the enum to reject the value.');
        } catch (\ValueError $error) {
            self::assertStringContainsString($enum, $error->getMessage());
            self::assertStringNotContainsString((string)$invalid, $error->getMessage());
            self::assertNull($error->getPrevious());
        }
    }

    public static function applicationFactories(): iterable
    {
        yield 'different method' => ['enum:' . NumericStatus::class . '::parse'];
        yield 'custom from' => ['class:' . CustomStatus::class . '::from'];
    }

    /** @dataProvider applicationFactories */
    public function testCustomEnumFactoryKeepsItsOwnFailure(string $cast): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('Application status check');
        ResultMapHelper::castValue('invalid', $cast);
    }

    public function testOptionalFactoryCanReturnNull(): void
    {
        self::assertNull(ResultMapHelper::castValue('invalid', 'enum:' . UserStatus::class . '::tryFrom'));
    }

    public static function invalidTargets(): iterable
    {
        yield ['enum:stdClass', "Enum 'stdClass' not found for cast"];
        yield ['class:MissingType', "Class 'MissingType' not found for cast"];
        yield ['class:stdClass::create', "Class 'stdClass' does not support cast method 'create'"];
        yield ['enum:' . CustomStatus::class, "Enum '" . CustomStatus::class . "' is not backed; specify cast method"];
    }

    /** @dataProvider invalidTargets */
    public function testInvalidTargetFailsBeforeReadingTheValue(string $cast, string $message): void
    {
        try {
            ResultMapHelper::castValue('private-status', $cast);
            self::fail('Expected a cast configuration error');
        } catch (\RuntimeException $error) {
            self::assertSame($message, $error->getMessage());
        }
    }

    public function testInvalidBackingTypeStillFailsInFrom(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('::from()');
        ResultMapHelper::castValue('1', 'enum:' . NumericStatus::class);
    }

    public function testStrictCastExceptionDoesNotIncludeRawValue(): void
    {
        $secret = 'super-secret-value';

        try {
            ResultMapHelper::castValue($secret, 'strict:int');
            self::fail('Expected strict cast exception.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Strict int cast failed', $e->getMessage());
            self::assertStringNotContainsString($secret, $e->getMessage());
            self::assertStringContainsString('string(len=' . strlen($secret) . ')', $e->getMessage());
        }
    }
}

