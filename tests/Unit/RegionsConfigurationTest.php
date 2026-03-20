<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cache\RegionsConfiguration;
use PHPUnit\Framework\TestCase;

final class RegionsConfigurationTest extends TestCase
{
    public function testDefaultLifetimeIsUsedWhenRegionIsNotConfigured(): void
    {
        $config = new RegionsConfiguration(120);

        $this->assertSame(120, $config->getDefaultLifetime());
        $this->assertSame(120, $config->getLifetime('users'));
        $this->assertFalse($config->hasLifetime('users'));
    }

    public function testRegionLifetimeOverride(): void
    {
        $config = new RegionsConfiguration(120, ['users' => 30]);

        $this->assertTrue($config->hasLifetime('users'));
        $this->assertSame(30, $config->getLifetime('users'));
        $this->assertSame(120, $config->getLifetime('orders'));
    }

    public function testWithRegionLifetimeReturnsNewConfig(): void
    {
        $config = new RegionsConfiguration(120);
        $next = $config->withRegionLifetime('users', 15);

        $this->assertSame(120, $config->getLifetime('users'));
        $this->assertSame(15, $next->getLifetime('users'));
    }

    public function testNegativeDefaultLifetimeIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Default region lifetime must be >= 0.');

        new RegionsConfiguration(-1);
    }

    public function testEmptyRegionNameIsRejected(): void
    {
        $config = new RegionsConfiguration(60);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Region name must not be empty.');

        $config->getLifetime('  ');
    }
}
