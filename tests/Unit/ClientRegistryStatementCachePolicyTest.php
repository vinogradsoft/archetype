<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\PdoClientFactory;
use Test\Support\SqliteAccess;
use PHPUnit\Framework\TestCase;

final class ClientRegistryStatementCachePolicyTest extends TestCase
{
    public function testDefaultStatementCacheSizeIsEnabled(): void
    {
        $size = $this->capacity([]);

        self::assertSame(128, $size);
    }

    public function testStatementCacheBooleanSwitchesPolicy(): void
    {
        self::assertSame(0, $this->capacity(['statement_cache' => false]));
        self::assertSame(128, $this->capacity(['statement_cache' => true]));
        self::assertSame(0, $this->capacity(['statement_cache' => 'off']));
        self::assertSame(128, $this->capacity(['statement_cache' => 'on']));
    }

    public function testStatementCacheSizeOverridesPolicy(): void
    {
        self::assertSame(64, $this->capacity(['statement_cache_size' => 64]));
        self::assertSame(256, $this->capacity(['statement_cache_size' => '256']));
        self::assertSame(0, $this->capacity(['statement_cache_size' => 0]));
        self::assertSame(0, $this->capacity(['statement_cache_size' => '-10']));
        self::assertSame(128, $this->capacity(['statement_cache_size' => '   ']));
    }

    public function testInvalidStatementCacheSizeThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Invalid statement_cache_size 'abc'. Expected integer >= 0.");
        $this->capacity(['statement_cache_size' => 'abc']);
    }

    private function capacity(array $params): int
    {
        $client = (new PdoClientFactory(SqliteAccess::class))->create('test', $params);
        return $client->statementCacheStats()['capacity'];
    }
}
