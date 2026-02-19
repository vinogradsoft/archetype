<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\AbstractPdoDatabaseAccess;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Tool\DiagnosticsTool;
use PDO;
use PHPUnit\Framework\TestCase;

final class DiagnosticsReturningCapabilitiesTest extends TestCase
{
    public function testRuntimeMetricsContainReturningCapabilities(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_sqlite driver is not available');
        }

        $registry = new ClientRegistry();
        $registry->register('default', function (): PdoClient {
            return new PdoClient($this->sqliteAccess(), null, 0, 'auto', true);
        });

        $tool = new DiagnosticsTool();
        $method = new \ReflectionMethod(DiagnosticsTool::class, 'collectRuntimeMetrics');
        $method->setAccessible(true);

        /** @var array<string,mixed> $metrics */
        $metrics = $method->invoke($tool, $registry);

        self::assertArrayHasKey('returning', $metrics);
        self::assertArrayHasKey('default', $metrics['returning']);
        self::assertSame('supported', $metrics['returning']['default']['status']);
        self::assertSame('auto', $metrics['returning']['default']['mode']);
        self::assertSame('sqlite', $metrics['returning']['default']['driver']);
        self::assertArrayHasKey('capabilities', $metrics);
        self::assertArrayHasKey('default', $metrics['capabilities']);
        self::assertTrue($metrics['capabilities']['default']['transactions']);
        self::assertTrue($metrics['capabilities']['default']['returning']);
        self::assertTrue($metrics['capabilities']['default']['stream']);
        self::assertArrayHasKey('transactionExecutor', $metrics);
        self::assertArrayHasKey('default', $metrics['transactionExecutor']);
        self::assertSame('test', $metrics['transactionExecutor']['default']['name']);
        self::assertSame(0, $metrics['transactionExecutor']['default']['level']);
        self::assertTrue($metrics['transactionExecutor']['default']['supportsTransactions']);
    }

    private function sqliteAccess(): AbstractPdoDatabaseAccess
    {
        return new class (['connection_name' => 'test']) extends AbstractPdoDatabaseAccess {
            public function getDsn(): string
            {
                return 'sqlite::memory:';
            }
        };
    }
}
