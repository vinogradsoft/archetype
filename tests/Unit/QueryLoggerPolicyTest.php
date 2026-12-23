<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Diagnostics\QueryLogger;
use Archetype\Diagnostics\QueryLoggerPolicy;
use PHPUnit\Framework\TestCase;

/** @group security */
final class QueryLoggerPolicyTest extends TestCase
{
    public function testProductionPolicyAllowsNullLogger(): void
    {
        self::assertTrue(QueryLoggerPolicy::isProductionSafe(null));
        QueryLoggerPolicy::assertProductionSafe(null, 'db-default');
        self::assertNull(QueryLoggerPolicy::productionViolation(null));
    }

    public function testProductionPolicyAllowsForProductionLogger(): void
    {
        $sink = static function (): void {
        };
        $logger = QueryLogger::forProduction($sink);

        self::assertTrue(QueryLoggerPolicy::isProductionSafe($logger));
        QueryLoggerPolicy::assertProductionSafe($logger, 'db-main');
        self::assertNull(QueryLoggerPolicy::productionViolation($logger));
    }

    public function testProductionPolicyRejectsQueryLoggerWithoutRedaction(): void
    {
        $sink = static function (): void {
        };
        $logger = new QueryLogger($sink, minLevel: 'debug');

        self::assertFalse(QueryLoggerPolicy::isProductionSafe($logger));
        self::assertStringContainsString(
            'bind redaction is disabled',
            (string)QueryLoggerPolicy::productionViolation($logger)
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsafe production query logger policy (db-main)');
        QueryLoggerPolicy::assertProductionSafe($logger, 'db-main');
    }

    public function testProductionPolicyRejectsNonQueryLoggerCallable(): void
    {
        $logger = static function (
            string $kind,
            string $sql,
            ?array $bind,
            string $conn,
            ?float $duration
        ): void {
        };

        self::assertFalse(QueryLoggerPolicy::isProductionSafe($logger));
        self::assertStringContainsString(
            'logger must be QueryLogger',
            (string)QueryLoggerPolicy::productionViolation($logger)
        );
    }

    public function testProductionPolicySupportsArrayCallableForm(): void
    {
        $sink = static function (): void {
        };
        $queryLogger = QueryLogger::forProduction($sink);
        $callable = [$queryLogger, '__invoke'];

        self::assertTrue(QueryLoggerPolicy::isProductionSafe($callable));
        QueryLoggerPolicy::assertProductionSafe($callable, 'db-main');
        self::assertNull(QueryLoggerPolicy::productionViolation($callable));
    }

    public function testProductionPolicyRejectsArrayCallableWithNonInvokeMethod(): void
    {
        $sink = static function (): void {
        };
        $queryLogger = QueryLogger::forProduction($sink);
        $callable = [$queryLogger, 'isBindRedactionEnabled'];

        self::assertFalse(QueryLoggerPolicy::isProductionSafe($callable));
        self::assertStringContainsString(
            'logger must be QueryLogger',
            (string)QueryLoggerPolicy::productionViolation($callable)
        );
    }

    public function testProductionPolicyRejectsArrayCallableWithNonCanonicalInvokeVariant(): void
    {
        $sink = static function (): void {
        };
        $queryLogger = QueryLogger::forProduction($sink);
        $callable = [$queryLogger, '__INVOKE'];

        self::assertFalse(QueryLoggerPolicy::isProductionSafe($callable));
        self::assertStringContainsString(
            'logger must be QueryLogger',
            (string)QueryLoggerPolicy::productionViolation($callable)
        );
    }

    public function testProductionPolicyRejectsInvalidContextLabels(): void
    {
        $sink = static function (): void {
        };
        $logger = QueryLogger::forProduction($sink);

        $invalid = [
            '',
            '   ',
            ' db-main',
            'db-main ',
            "db-main\t",
            "db-main\n",
            "db-main\nprod",
            str_repeat('a', 129),
        ];

        foreach ($invalid as $context) {
            try {
                QueryLoggerPolicy::assertProductionSafe($logger, $context);
                self::fail("Expected invalid context '{$context}' to be rejected");
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('Invalid query logger policy context', $e->getMessage());
            }
        }
    }
}
