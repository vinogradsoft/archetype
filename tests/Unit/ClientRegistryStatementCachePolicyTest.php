<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\ClientRegistry;
use PHPUnit\Framework\TestCase;

final class ClientRegistryStatementCachePolicyTest extends TestCase
{
    public function testDefaultStatementCacheSizeIsEnabled(): void
    {
        $registry = new ClientRegistry();
        $size = $this->resolveStatementCacheSize($registry, []);

        self::assertSame(128, $size);
    }

    public function testStatementCacheBooleanSwitchesPolicy(): void
    {
        $registry = new ClientRegistry();

        self::assertSame(0, $this->resolveStatementCacheSize($registry, ['statement_cache' => false]));
        self::assertSame(128, $this->resolveStatementCacheSize($registry, ['statement_cache' => true]));
        self::assertSame(0, $this->resolveStatementCacheSize($registry, ['statement_cache' => 'off']));
        self::assertSame(128, $this->resolveStatementCacheSize($registry, ['statement_cache' => 'on']));
    }

    public function testStatementCacheSizeOverridesPolicy(): void
    {
        $registry = new ClientRegistry();

        self::assertSame(64, $this->resolveStatementCacheSize($registry, ['statement_cache_size' => 64]));
        self::assertSame(256, $this->resolveStatementCacheSize($registry, ['statement_cache_size' => '256']));
        self::assertSame(0, $this->resolveStatementCacheSize($registry, ['statement_cache_size' => 0]));
        self::assertSame(0, $this->resolveStatementCacheSize($registry, ['statement_cache_size' => '-10']));
        self::assertSame(128, $this->resolveStatementCacheSize($registry, ['statement_cache_size' => '   ']));
    }

    public function testInvalidStatementCacheSizeThrows(): void
    {
        $registry = new ClientRegistry();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Invalid statement_cache_size 'abc'. Expected integer >= 0.");
        $this->resolveStatementCacheSize($registry, ['statement_cache_size' => 'abc']);
    }

    private function resolveStatementCacheSize(ClientRegistry $registry, array $params): int
    {
        $method = new \ReflectionMethod(ClientRegistry::class, 'resolveStatementCacheSize');
        $method->setAccessible(true);

        /** @var int $size */
        $size = $method->invoke($registry, $params);
        return $size;
    }
}
