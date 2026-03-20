<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cli\ArchetypeApplication;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class L2CacheCommandTest extends TestCase
{
    private ?string $tmpDir = null;

    protected function tearDown(): void
    {
        if ($this->tmpDir !== null && is_dir($this->tmpDir)) {
            $this->deleteDir($this->tmpDir);
        }
        $this->tmpDir = null;
    }

    public function testSummaryOutputPrintsCachesAndRegions(): void
    {
        $bootstrap = $this->writeBootstrap('summary.php');

        $app = new ArchetypeApplication();
        $command = $app->find('l2-cache');
        $tester = new CommandTester($command);

        $exit = $tester->execute([
            '--bootstrap' => $bootstrap,
            '--bootstrap-policy' => 'any',
            '--list' => true,
        ]);

        self::assertSame(0, $exit);
        $text = $tester->getDisplay();
        self::assertStringContainsString('L2 cache:', $text);
        self::assertStringContainsString('Selected caches: posts, users', $text);
        self::assertStringContainsString('Cache entries:', $text);
        self::assertStringContainsString('- posts', $text);
        self::assertStringContainsString('- users', $text);
        self::assertStringContainsString('Configuration:', $text);
        self::assertStringContainsString('Totals:', $text);
        self::assertStringContainsString('Regions:', $text);
        self::assertStringContainsString('posts.comments: kinds=collection', $text);
        self::assertStringContainsString('users.entity: kinds=entity', $text);
        self::assertStringContainsString('users.list: kinds=query', $text);
    }

    public function testJsonOutputReportsEvictionActionsForSelectedMapper(): void
    {
        $bootstrap = $this->writeBootstrap('evict.php');

        $app = new ArchetypeApplication();
        $command = $app->find('l2-cache');
        $tester = new CommandTester($command);

        $exit = $tester->execute([
            '--bootstrap' => $bootstrap,
            '--bootstrap-policy' => 'any',
            '--mapper' => ['users'],
            '--evict-entity-region' => ['App\\Entity\\User'],
            '--evict-query-region' => ['users.list'],
            '--json' => true,
        ]);

        self::assertSame(0, $exit);
        $decoded = json_decode($tester->getDisplay(), true);
        self::assertIsArray($decoded);
        self::assertSame(['posts', 'users'], $decoded['caches']['available'] ?? null);
        self::assertSame(['users'], $decoded['caches']['selected'] ?? null);
        self::assertSame(
            [
                ['kind' => 'entity-region', 'target' => 'App\\Entity\\User'],
                ['kind' => 'query-region', 'target' => 'users.list'],
            ],
            $decoded['actions'] ?? null
        );
        self::assertSame(2, $decoded['summary']['totals']['regionEvictions'] ?? null);
        self::assertArrayHasKey('users.entity', $decoded['summary']['regions'] ?? []);
        self::assertArrayNotHasKey('posts.comments', $decoded['summary']['regions'] ?? []);
    }

    private function writeBootstrap(string $name): string
    {
        $dir = $this->mkdirPath('bootstrap');
        $path = $dir . '/' . $name;
        $php = <<<'PHP'
<?php
declare(strict_types=1);

$logger = new \Archetype\Cache\StatisticsCacheLogger();
$logger->hit('users.entity', 'u:1');
$logger->miss('users.list', 'q:1');
$logger->put('posts.comments', 'c:1');

$users = new class ($logger) implements \Archetype\Cache\L2CacheApi {
    public function __construct(private \Archetype\Cache\StatisticsCacheLogger $logger) {}

    public function containsEntity(string $type, array|int|string $id): bool
    {
        return false;
    }

    public function evictEntity(string $type, array|int|string $id): void
    {
    }

    public function evictEntityRegion(string $type): void
    {
        $this->logger->evictRegion('users.entity');
    }

    public function entityCacheRegions(): array
    {
        return ['users.entity'];
    }

    public function containsCollection(string $relationId, array $params): bool
    {
        return false;
    }

    public function evictCollection(string $relationId, array $params): void
    {
    }

    public function evictCollectionRegion(string $relationId): void
    {
    }

    public function collectionCacheRegions(): array
    {
        return [];
    }

    public function queryCacheRegions(): array
    {
        return ['users.list'];
    }

    public function evictQueryRegions(?array $regions = null): void
    {
        foreach (($regions ?? ['users.list']) as $region) {
            $this->logger->evictRegion($region);
        }
    }

    public function evictAllRegions(): void
    {
        $this->logger->evictRegion('users.entity');
        $this->logger->evictRegion('users.list');
    }
};

$posts = new class ($logger) implements \Archetype\Cache\L2CacheApi {
    public function __construct(private \Archetype\Cache\StatisticsCacheLogger $logger) {}

    public function containsEntity(string $type, array|int|string $id): bool
    {
        return false;
    }

    public function evictEntity(string $type, array|int|string $id): void
    {
    }

    public function evictEntityRegion(string $type): void
    {
    }

    public function entityCacheRegions(): array
    {
        return [];
    }

    public function containsCollection(string $relationId, array $params): bool
    {
        return false;
    }

    public function evictCollection(string $relationId, array $params): void
    {
    }

    public function evictCollectionRegion(string $relationId): void
    {
        $this->logger->evictRegion('posts.comments');
    }

    public function collectionCacheRegions(): array
    {
        return ['posts.comments'];
    }

    public function queryCacheRegions(): array
    {
        return [];
    }

    public function evictQueryRegions(?array $regions = null): void
    {
    }

    public function evictAllRegions(): void
    {
        $this->logger->evictRegion('posts.comments');
    }
};

return new \Archetype\Cache\L2CacheRuntime([
    'users' => $users,
    'posts' => $posts,
], null, $logger);
PHP;

        file_put_contents($path, $php);
        return $path;
    }

    private function mkdirPath(string $name): string
    {
        if ($this->tmpDir === null) {
            $this->tmpDir = sys_get_temp_dir() . '/archetype-l2-cache-command-' . bin2hex(random_bytes(6));
            mkdir($this->tmpDir, 0775, true);
        }

        $path = $this->tmpDir . '/' . $name;
        if (!is_dir($path)) {
            mkdir($path, 0775, true);
        }
        return $path;
    }

    private function deleteDir(string $path): void
    {
        $items = scandir($path);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path . '/' . $item;
            if (is_dir($full)) {
                $this->deleteDir($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($path);
    }
}
