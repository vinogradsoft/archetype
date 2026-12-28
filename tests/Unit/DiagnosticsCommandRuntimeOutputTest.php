<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cli\DiagnosticsCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

final class DiagnosticsCommandRuntimeOutputTest extends TestCase
{
    public function testOfflineMergeReportsOneMapperWithoutClaimingSqlWasChecked(): void
    {
        $command = new CommandTester(new DiagnosticsCommand());
        $exit = $command->execute([
            '--in' => __DIR__ . '/../fixtures/xml/merge/weather',
            '--list' => true,
            '--no-sql' => true,
            '--strict' => true,
        ]);
        self::assertSame(0, $exit);
        $display = $command->getDisplay();
        self::assertSame(3, substr_count($display, 'stations.xml'));
        self::assertStringContainsString('Parsed: 1 mapper(s)', $display);
        self::assertStringContainsString('SQL validation skipped (--no-sql)', $display);
        self::assertStringNotContainsString('SQL validation OK', $display);
    }

    /** @group security */
    public function testEveryRuntimeMetricStaysOnItsOwnLine(): void
    {
        $name = "Ветер<info>\nВосток\u{0085}";
        $metrics = [
            'statementCache' => [$name => ['enabled' => true]],
            'returning' => [$name => ['status' => "ok\tA", 'driver' => "pg\r1", 'detail' => '<comment>test</comment>']],
            'capabilities' => [$name => []],
            'transactionExecutor' => [$name => ['name' => "default\x1B"]],
        ];
        $method = new \ReflectionMethod(DiagnosticsCommand::class, 'writeRuntimeSummary');
        foreach ([true, false] as $decorated) {
            $output = new BufferedOutput(decorated: $decorated);
            $method->invoke(new DiagnosticsCommand(), $output, $metrics);
            $text = $output->fetch();
            self::assertSame(4, substr_count($text, '    - Ветер<info>\nВосток\u0085: '));
            self::assertStringContainsString('status=ok\tA, mode=auto, strict=false, driver=pg\r1, detail=<comment>test</comment>', $text);
            self::assertStringContainsString('name=default\x1B, tx=unknown', $text);
            self::assertSame(9, substr_count($text, "\n"));
        }
    }

    public function testWriteRuntimeSummaryPrintsReturningAndStatementCache(): void
    {
        $command = new DiagnosticsCommand();
        $output = new BufferedOutput();

        $method = new \ReflectionMethod(DiagnosticsCommand::class, 'writeRuntimeSummary');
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
                'reports' => [
                    'name' => 'reports',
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
        self::assertStringContainsString('reports: name=reports, tx=off, level=0', $text);
        self::assertStringContainsString('legacy: name=legacy, tx=unknown, level=1', $text);
    }
}
