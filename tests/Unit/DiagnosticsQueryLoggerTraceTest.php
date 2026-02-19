<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Diagnostics\QueryLogger;
use PHPUnit\Framework\TestCase;

final class DiagnosticsQueryLoggerTraceTest extends TestCase
{
    public function testLegacySinkReceivesClassicShape(): void
    {
        $captured = null;
        $logger = new QueryLogger(
            sink: static function (
                string $kind,
                string $sql,
                ?array $bind,
                string $conn,
                ?float $durationMs
            ) use (&$captured): void {
                $captured = [$kind, $sql, $bind, $conn, $durationMs];
            }
        );

        $logger('select', 'SELECT 1', ['id' => 1], 'default', 1.25);

        self::assertSame('select', $captured[0]);
        self::assertSame('SELECT 1', $captured[1]);
        self::assertSame(['id' => 1], $captured[2]);
        self::assertSame('default', $captured[3]);
        self::assertSame(1.25, $captured[4]);
    }

    public function testExtendedSinkReceivesLevelAndDuration(): void
    {
        $captured = null;
        $logger = new QueryLogger(
            sink: static function (
                string $level,
                string $kind,
                string $sql,
                ?array $bind,
                string $conn,
                ?float $durationMs
            ) use (&$captured): void {
                $captured = [$level, $kind, $sql, $bind, $conn, $durationMs];
            }
        );

        $logger('select', 'SELECT 1', null, 'default', 2.5);

        self::assertSame('debug', $captured[0]);
        self::assertSame('select', $captured[1]);
        self::assertSame('SELECT 1', $captured[2]);
        self::assertSame('default', $captured[4]);
        self::assertSame(2.5, $captured[5]);
    }

    public function testTraceContextIsPassedToSevenArgSinkAndHook(): void
    {
        $captured = null;
        $event = null;
        $logger = new QueryLogger(
            sink: static function (
                string $level,
                string $kind,
                string $sql,
                ?array $bind,
                string $conn,
                ?float $durationMs,
                array $trace
            ) use (&$captured): void {
                $captured = [$level, $kind, $sql, $bind, $conn, $durationMs, $trace];
            },
            traceContextProvider: static fn (): array => [
                'trace_id' => 'trace-1',
                'span_id' => 'span-1',
                'request_id' => 'req-1',
            ],
            traceHook: static function (array $payload) use (&$event): void {
                $event = $payload;
            }
        );

        $logger('select', 'SELECT 1', ['id' => 10], 'default', 3.75);

        self::assertSame('debug', $captured[0]);
        self::assertSame(['id' => 10], $captured[3]);
        self::assertSame(3.75, $captured[5]);
        self::assertSame('trace-1', $captured[6]['trace_id']);
        self::assertSame('span-1', $captured[6]['span_id']);
        self::assertSame('req-1', $captured[6]['request_id']);

        self::assertIsArray($event);
        self::assertSame('select', $event['kind']);
        self::assertSame('SELECT 1', $event['sql']);
        self::assertSame(3.75, $event['duration_ms']);
        self::assertSame('trace-1', $event['trace']['trace_id']);
    }

    public function testSlowQueryHookReceivesExplainPayload(): void
    {
        $slowEvent = null;
        $logger = new QueryLogger(
            sink: static function (
                string $level,
                string $kind,
                string $sql,
                ?array $bind,
                string $conn,
                ?float $durationMs
            ): void {
            },
            slowThresholdMs: 10.0,
            slowQueryHook: static function (array $event) use (&$slowEvent): void {
                $slowEvent = $event;
            },
            explainProvider: static function (
                string $kind,
                string $sql,
                ?array $bind,
                string $connection
            ): array {
                return ['plan' => 'Seq Scan', 'kind' => $kind, 'conn' => $connection, 'bind' => $bind];
            }
        );

        $logger('select', 'SELECT * FROM users WHERE id = :id', ['id' => 10], 'default', 25.0);

        self::assertIsArray($slowEvent);
        self::assertTrue($slowEvent['slow']);
        self::assertSame(10.0, $slowEvent['slow_threshold_ms']);
        self::assertSame('Seq Scan', $slowEvent['explain']['plan']);
        self::assertSame('default', $slowEvent['explain']['conn']);
    }

    public function testExplainProviderErrorIsCapturedAndDoesNotBreakFlow(): void
    {
        $slowEvent = null;
        $logger = new QueryLogger(
            sink: static function (
                string $level,
                string $kind,
                string $sql,
                ?array $bind,
                string $conn,
                ?float $durationMs
            ): void {
            },
            slowThresholdMs: 5.0,
            slowQueryHook: static function (array $event) use (&$slowEvent): void {
                $slowEvent = $event;
            },
            explainProvider: static function (): array {
                throw new \RuntimeException('explain unavailable');
            }
        );

        $logger('select', 'SELECT 1', null, 'default', 8.0);

        self::assertIsArray($slowEvent);
        self::assertSame('explain unavailable', $slowEvent['explain_error']);
        self::assertArrayNotHasKey('explain', $slowEvent);
    }

    public function testSlowHookIsNotSuppressedBySampling(): void
    {
        $slowEvent = null;
        $sinkCalled = false;
        $logger = new QueryLogger(
            sink: static function () use (&$sinkCalled): void {
                $sinkCalled = true;
            },
            sampleRate: 0.0,
            slowThresholdMs: 1.0,
            slowQueryHook: static function (array $event) use (&$slowEvent): void {
                $slowEvent = $event;
            }
        );

        $logger('select', 'SELECT 1', null, 'default', 2.0);

        self::assertIsArray($slowEvent);
        self::assertTrue($slowEvent['slow']);
        self::assertFalse($sinkCalled);
    }
}
