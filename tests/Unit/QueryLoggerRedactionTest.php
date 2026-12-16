<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Diagnostics\QueryLogger;
use PHPUnit\Framework\TestCase;

/** @group security */
final class QueryLoggerRedactionTest extends TestCase
{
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

    public function testBuiltInBindRedactorMasksSensitiveKeysRecursively(): void
    {
        $calls = [];
        $events = [];

        $sink = static function (...$args) use (&$calls): void {
            $calls[] = $args;
        };
        $traceHook = static function (array $event) use (&$events): void {
            $events[] = $event;
        };

        $logger = new QueryLogger(
            $sink,
            traceHook: $traceHook,
            bindRedactor: [QueryLogger::class, 'redactBindValues']
        );

        $bind = [
            'db_password' => 's3cr3t',
            'oauthClientSecret' => 'client-secret',
            'safe' => 'ok',
            'nested' => [
                'access-token' => 'token-value',
                'profile' => [
                    'id_token' => 'id-token-value',
                    'name' => 'alice',
                ],
            ],
            'items' => [
                ['api_key' => 'k1', 'label' => 'first'],
            ],
        ];

        $logger('select', 'SELECT 1', $bind, 'default', 1.23);

        $expected = [
            'db_password' => '<redacted>',
            'oauthClientSecret' => '<redacted>',
            'safe' => 'ok',
            'nested' => [
                'access-token' => '<redacted>',
                'profile' => [
                    'id_token' => '<redacted>',
                    'name' => 'alice',
                ],
            ],
            'items' => [
                ['api_key' => '<redacted>', 'label' => 'first'],
            ],
        ];

        $this->assertCount(1, $calls);
        $this->assertSame($expected, $calls[0][3]);
        $this->assertCount(1, $events);
        $this->assertSame($expected, $events[0]['bind'] ?? null);
    }

    public function testBuiltInBindRedactorAllowsNullBindValues(): void
    {
        $calls = [];
        $sink = static function (...$args) use (&$calls): void {
            $calls[] = $args;
        };

        $logger = new QueryLogger(
            $sink,
            bindRedactor: [QueryLogger::class, 'redactBindValues']
        );
        $logger('select', 'SELECT 1', null, 'default', 0.1);

        $this->assertCount(1, $calls);
        $this->assertNull($calls[0][3] ?? null);
    }

    public function testForProductionEnablesBuiltInBindRedactionByDefault(): void
    {
        $calls = [];
        $sink = static function (...$args) use (&$calls): void {
            $calls[] = $args;
        };

        $logger = QueryLogger::forProduction($sink, minLevel: 'debug');
        $this->assertTrue($logger->isBindRedactionEnabled());

        $logger('select', 'SELECT 1', ['password' => 'secret', 'safe' => 'ok'], 'default', 0.1);

        $this->assertCount(1, $calls);
        $this->assertSame(['password' => '<redacted>', 'safe' => 'ok'], $calls[0][3]);
    }

    public function testForProductionAllowsCustomBindRedactorOverride(): void
    {
        $calls = [];
        $sink = static function (...$args) use (&$calls): void {
            $calls[] = $args;
        };
        $customRedactor = static function (?array $bind): ?array {
            if ($bind === null) {
                return null;
            }
            return ['custom' => true];
        };

        $logger = QueryLogger::forProduction($sink, minLevel: 'debug', bindRedactor: $customRedactor);
        $this->assertTrue($logger->isBindRedactionEnabled());

        $logger('select', 'SELECT 1', ['password' => 'secret'], 'default', 0.1);

        $this->assertCount(1, $calls);
        $this->assertSame(['custom' => true], $calls[0][3]);
    }
}
