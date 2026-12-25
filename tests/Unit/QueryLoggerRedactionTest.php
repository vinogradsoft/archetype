<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Diagnostics\QueryLogger;
use Archetype\Diagnostics\QueryLoggerPolicy;
use Archetype\Diagnostics\QueryNPlusOneDetector;
use PHPUnit\Framework\TestCase;

/** @group security */
final class QueryLoggerRedactionTest extends TestCase
{
    public function testProductionUsesOneExplicitProjectionForAllOutputs(): void
    {
        $seen = $calls = $trace = $slow = [];
        $logger = QueryLogger::forProduction(
            static function (...$args) use (&$calls): void { $calls[] = $args; },
            slowThresholdMs: 1,
            traceHook: static function (array $event) use (&$trace): void { $trace[] = $event; },
            slowQueryHook: static function (array $event) use (&$slow): void { $slow[] = $event; },
            bindRedactor: static function (?array $values) use (&$seen): array {
                $seen[] = $values;
                return ['count' => count($values ?? [])];
            },
        );
        QueryLoggerPolicy::assertProductionSafe($logger);
        $bindings = [':id' => null, 'user__password_1' => 'sample-input'];
        $logger('select', "SELECT 'literal', :id, :user__password_1", $bindings, 'default', 2.0);
        self::assertSame([$bindings], $seen);
        self::assertSame([['count' => 2]], array_column($calls, 3));
        self::assertSame([['count' => 2]], array_column($trace, 'bind'));
        self::assertSame([['count' => 2]], array_column($slow, 'bind'));
        self::assertStringContainsString("'literal'", $calls[0][2]);
        self::assertStringNotContainsString('sample-input', json_encode([$calls, $trace, $slow], JSON_THROW_ON_ERROR));
    }

    public function testOmittedValuesStillCountForNPlusOneAndSlowQueries(): void
    {
        $detector = new QueryNPlusOneDetector(minCount: 2, minUniqueBinds: 2);
        $slow = $events = $explain = [];
        $logger = QueryLogger::forProduction(
            static function (...$args) use (&$events): void { $events[] = $args; },
            nPlusOne: $detector,
            sampleRate: 0,
            slowThresholdMs: 1,
            slowQueryHook: static function (array $event) use (&$slow): void { $slow[] = $event; },
            explainProvider: static function ($kind, $sql, $bind) use (&$explain): array {
                $explain[] = $bind;
                return ['plan' => 'scan'];
            },
        );
        foreach (['sample-A', 'sample-B'] as $value) {
            $logger('select', 'SELECT ?', [$value], 'default', 2.0);
        }
        self::assertSame([], $events);
        self::assertSame(2, $detector->snapshot()['suspects'][0]['uniqueBinds']);
        self::assertSame([['sample-A'], ['sample-B']], $explain);
        self::assertSame([['plan' => 'scan'], ['plan' => 'scan']], array_column($slow, 'explain'));
        self::assertSame([null, null], array_column($slow, 'bind'));
    }

    public function testRedactedEventsDoNotIncludeTheExplainExceptionText(): void
    {
        $events = [];
        $logger = QueryLogger::forProduction(
            static function (): void {},
            slowThresholdMs: 1,
            traceHook: static function (array $event) use (&$events): void { $events[] = $event; },
            slowQueryHook: static function (array $event) use (&$events): void { $events[] = $event; },
            explainProvider: static function ($kind, $sql, $bind): never {
                throw new \RuntimeException('Cannot explain ' . $bind['token']);
            },
        );
        $logger('select', 'SELECT :token', ['token' => 'sample-token'], 'default', 2.0);
        self::assertCount(2, array_column($events, 'explain_error'));
        self::assertStringNotContainsString('sample-token', json_encode($events, JSON_THROW_ON_ERROR));
    }

    public function testBindRedactorIsAppliedToSinkAndHooks(): void
    {
        $calls = [];
        $events = [];

        $sink = static function (...$args) use (&$calls): void {
            $calls[] = $args;
        };
        $traceHook = static function (array $event) use (&$events): void {
            $events[] = $event;
        };
        $redactor = static function (?array $bind): ?array {
            if ($bind === null) {
                return null;
            }
            $out = [];
            foreach ($bind as $k => $v) {
                $out[$k] = '<redacted>';
            }
            return $out;
        };

        $logger = new QueryLogger($sink, traceHook: $traceHook, bindRedactor: $redactor);
        $logger('select', 'SELECT 1', ['password' => 'secret'], 'default', 1.23);

        $this->assertCount(1, $calls);
        $this->assertSame(['password' => '<redacted>'], $calls[0][3]);

        $this->assertCount(1, $events);
        $this->assertSame(['password' => '<redacted>'], $events[0]['bind'] ?? null);
    }

    public function testProductionOmitsAllBindingsForTheFiveArgumentSink(): void
    {
        $calls = [];
        $logger = QueryLogger::forProduction(
            static function ($kind, $sql, $bind, $connection, $duration) use (&$calls): void {
                $calls[] = [$kind, $sql, $bind, $connection, $duration];
            },
            minLevel: 'debug',
        );
        self::assertTrue($logger->isBindRedactionEnabled());
        foreach ([null, [], ['password' => 'sample', 'id' => 7], [[1, 'int']], ['nested' => ['token' => 'sample']]] as $bind) {
            $logger('select', 'SELECT 1', $bind, 'default', 0.1);
            self::assertSame(['select', 'SELECT 1', null, 'default', 0.1], array_pop($calls));
        }
    }

    public function testAnInvalidRedactorResultIsNeverForwarded(): void
    {
        $logger = QueryLogger::forProduction(
            static fn() => self::fail('Unexpected output'),
            minLevel: 'debug',
            bindRedactor: static fn() => 'invalid',
        );
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Bind redactor must return array or null.');
        $logger('select', 'SELECT ?', [1], 'default');
    }
}
