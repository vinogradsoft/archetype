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

    public function testZeroLifetimeAndRemovingAnOverridePreservePreviousConfigurations(): void
    {
        $empty = new RegionsConfiguration();
        self::assertSame(0, $empty->getDefaultLifetime());
        $override = $empty->withRegionLifetime(' 0 ', 0)->withDefaultLifetime(20);
        self::assertSame(['0' => 0], $override->all());
        self::assertTrue($override->hasLifetime('0'));
        self::assertSame(0, $override->getLifetime('0'));
        $removed = $override->withoutRegionLifetime('0');
        self::assertSame([], $removed->all());
        self::assertSame(20, $removed->getLifetime('0'));
        self::assertFalse($removed->hasLifetime('0'));
        self::assertSame(0, $override->withDefaultLifetime(0)->getDefaultLifetime());
        self::assertSame(20, $override->getDefaultLifetime());
    }

    public function testNegativeLifetimesAreRejectedForEveryConfigurationPath(): void
    {
        $config = new RegionsConfiguration();
        foreach ([
            fn() => new RegionsConfiguration(0, ['users' => -1]),
            fn() => $config->withDefaultLifetime(-1),
            fn() => $config->withRegionLifetime('users', -1),
        ] as $change) {
            try {
                $change();
                self::fail('Expected a negative lifetime to be rejected');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('must be >= 0', $error->getMessage());
            }
        }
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
