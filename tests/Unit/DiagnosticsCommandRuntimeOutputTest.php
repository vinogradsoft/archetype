<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cli\DiagnosticsCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

final class DiagnosticsCommandRuntimeOutputTest extends TestCase
{
    public function testWriteRuntimeSummaryPrintsReturningAndStatementCache(): void
    {
        $command = new DiagnosticsCommand();
        $output = new BufferedOutput();

        $method = new \ReflectionMethod(DiagnosticsCommand::class, 'writeRuntimeSummary');
        $method->setAccessible(true);
        $method->invoke($command, $output, [
            'statementCache' => [
                'default' => [
                    'enabled' => true,
                    'capacity' => 128,
                    'size' => 12,
                    'hits' => 10,
                    'misses' => 2,
                    'evictions' => 1,
                    'hitRatio' => 0.833333,
                ],
                'legacy' => [
                    'enabled' => false,
                    'capacity' => 0,
                    'size' => 0,
                    'hits' => 0,
                    'misses' => 0,
                    'evictions' => 0,
                    'hitRatio' => 0.0,
                ],
            ],
            'returning' => [
                'default' => [
                    'status' => 'supported',
                    'mode' => 'auto',
                    'strict' => true,
                    'driver' => 'pgsql',
                ],
                'legacy' => [
                    'status' => 'unknown',
                    'mode' => 'auto',
                    'strict' => false,
                    'driver' => 'mysql',
                    'detail' => 'probe failed',
                ],
            ],
            'transactionExecutor' => [
                'default' => [
                    'name' => 'default',
                    'level' => 0,
                    'supportsTransactions' => true,
                ],
                'http' => [
                    'name' => 'http',
                    'level' => 0,
                    'supportsTransactions' => false,
                ],
                'legacy' => [
                    'name' => 'legacy',
                    'level' => 1,
                    'supportsTransactions' => null,
                ],
            ],
        ]);

        $text = $output->fetch();
        self::assertStringContainsString('Runtime:', $text);
        self::assertStringContainsString('Statement cache:', $text);
        self::assertStringContainsString('default: on, cap=128', $text);
        self::assertStringContainsString('legacy: off, cap=0', $text);
        self::assertStringContainsString('recommendation: set statement_cache_size > 0 for production', $text);
        self::assertStringContainsString('Returning capability:', $text);
        self::assertStringContainsString('default: status=supported, mode=auto, strict=true, driver=pgsql', $text);
        self::assertStringContainsString('legacy: status=unknown, mode=auto, strict=false, driver=mysql, detail=probe failed', $text);
        self::assertStringContainsString('Transaction executor:', $text);
        self::assertStringContainsString('default: name=default, tx=on, level=0', $text);
        self::assertStringContainsString('http: name=http, tx=off, level=0', $text);
        self::assertStringContainsString('legacy: name=legacy, tx=unknown, level=1', $text);
    }
}
