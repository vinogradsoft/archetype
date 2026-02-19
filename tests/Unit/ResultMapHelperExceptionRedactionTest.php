<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Runtime\ResultMapHelper;
use PHPUnit\Framework\TestCase;

final class ResultMapHelperExceptionRedactionTest extends TestCase
{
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

