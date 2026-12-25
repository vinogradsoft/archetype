<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cache\FileQueryRevisions;
use Archetype\Cli\ArchetypeApplication;
use Archetype\Tool\L2CacheOptions;
use Archetype\Tool\L2CacheTool;
use Archetype\Tool\MappingLoader;
use Archetype\Tool\MappingOptions;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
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
        self::assertStringContainsString("  Cache entries:\n    - posts\n    - users\n", $tester->getDisplay(true));
        self::assertStringContainsString('Configuration:', $text);
        self::assertStringContainsString('Totals:', $text);
        self::assertStringContainsString('Regions:', $text);
        self::assertStringContainsString('posts.comments: kinds=collection', $text);
        self::assertStringContainsString('users.entity: kinds=entity', $text);
        self::assertStringContainsString('users.list: kinds=query', $text);
        self::assertStringContainsString('Bootstrap: ' . realpath($bootstrap), $text);
        self::assertStringContainsString('defaultLifetime=120', $text);
        self::assertStringContainsString('hits=1, misses=1, puts=1, evictions=0, regionEvictions=0, hitRate=0.500', $text);
        self::assertStringContainsString(
            'users.list: kinds=query, lifetime=30, explicit=true, hits=0, misses=1, puts=0, evictions=0, regionEvictions=0, hitRate=0.000',
            $text,
        );
        self::assertStringNotContainsString('Actions:', $text);
    }

    public function testRepeatedCollectionEvictionTargetsOneCacheOnce(): void
    {
        $tester = new CommandTester((new ArchetypeApplication())->find('l2-cache'));
        self::assertSame(0, $tester->execute([
            '--bootstrap' => $this->writeBootstrap('collection.php'), '--bootstrap-policy' => ' Any ',
            '--mapper' => ['posts'], '--evict-collection-region' => [' Post::comments ', 'Post::comments'],
        ]));
        $text = $tester->getDisplay(true);
        self::assertStringContainsString("  Actions:\n    - collection-region: Post::comments\n", $text);
        self::assertStringContainsString('posts.comments: kinds=collection, lifetime=120, explicit=false', $text);
        self::assertStringContainsString('regionEvictions=1', $text);
        self::assertStringNotContainsString('Cache entries:', $text);
        self::assertStringNotContainsString('users.entity', $text);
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

    /** @group security */
    public function testUnsafeRevisionCannotProduceASuccessfulEvictionReport(): void
    {
        $bootstrap = $this->writeBootstrap('revisions.php');
        $dir = dirname($bootstrap);
        self::assertTrue(chmod($dir, 0700));
        $revisions = new FileQueryRevisions($dir, 'cli');
        $stamp = $revisions->current('users.list');
        $path = glob($dir . '/*.revision')[0];
        file_put_contents($bootstrap, str_replace(
            '$this->logger->evictRegion($region);',
            <<<'PHP'
            (new \Archetype\Cache\FileQueryRevisions(__DIR__, 'cli'))->beginInvalidation($region)(true);
            $this->logger->evictRegion($region);
            PHP,
            file_get_contents($bootstrap),
        ));
        $app = new ArchetypeApplication();
        $app->setAutoExit(false);
        $tester = new ApplicationTester($app);
        $args = [
            'command' => 'l2-cache', '--bootstrap' => $bootstrap, '--bootstrap-policy' => 'any',
            '--mapper' => ['users'], '--evict-query-region' => ['users.list'], '--json' => true,
        ];
        self::assertTrue(chmod($path, 0664));
        self::assertSame(1, $tester->run($args));
        self::assertStringContainsString('revision file', $tester->getDisplay());
        self::assertStringNotContainsString('"actions"', $tester->getDisplay());
        self::assertTrue(chmod($path, 0600));
        self::assertSame($stamp, $revisions->current('users.list'));
        self::assertSame(0, $tester->run($args));
        self::assertNotSame($stamp, $revisions->current('users.list'));
    }

    public function testBlankMapperNeverBroadensAnEvictionToTheWholeRuntime(): void
    {
        $file = $this->mkdirPath('bootstrap') . '/must-not-run.php';
        file_put_contents($file, '<?php throw new RuntimeException("Unexpected bootstrap");');
        $tester = new CommandTester((new ArchetypeApplication())->find('l2-cache'));
        foreach ([[''], ['   '], ['users', ' ']] as $selectors) {
            self::assertSame(2, $tester->execute([
                '--bootstrap' => $file, '--bootstrap-policy' => 'any',
                '--mapper' => $selectors, '--evict-all' => true,
            ]));
            self::assertStringContainsString('Expected a non-empty name for --mapper', $tester->getDisplay());
        }
    }

    /** @group security */
    public function testInvalidBootstrapOptionsAreRejectedBeforeLoadingPhp(): void
    {
        $file = $this->mkdirPath('bootstrap') . '/must-not-run.php';
        file_put_contents($file, '<?php throw new RuntimeException("Unexpected bootstrap");');
        $tester = new CommandTester((new ArchetypeApplication())->find('l2-cache'));
        self::assertSame(1, $tester->execute([]));
        self::assertSame("Missing required option --bootstrap\n", $tester->getDisplay(true));
        foreach ([
            [[], 'Bootstrap file escapes repoRoot'],
            [['--bootstrap-policy' => 'wrong'], 'Invalid --bootstrap-policy'],
            [['--bootstrap-policy' => 'any', '--bootstrap' => 'file://' . $file], 'Failed to resolve bootstrap file: file://' . $file],
        ] as [$options, $message]) {
            self::assertSame(2, $tester->execute($options + ['--bootstrap' => $file]));
            self::assertStringContainsString($message, $tester->getDisplay());
        }
    }

    /** @group security */
    public function testRepoPolicyUsesCanonicalBootstrapAndChecksItsReturnType(): void
    {
        $file = $this->writeBootstrap('runtime.php');
        $tool = new L2CacheTool(dirname($file));
        $result = $tool->execute(new L2CacheOptions(dirname($file) . '/./runtime.php', evictAll: true));
        self::assertSame(realpath($file), $result->bootstrapPath);
        self::assertSame([['kind' => 'all', 'target' => '*']], $result->actions);
        self::assertSame(3, $result->summary['totals']['regionEvictions']);
        file_put_contents($file, '<?php return null;');
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('L2 cache bootstrap must return Archetype\Cache\L2CacheRuntime or Archetype\Cache\L2CacheApi');
        $tool->execute(new L2CacheOptions($file));
    }

    public function testInvalidEvictionTargetStopsAllActions(): void
    {
        $bootstrap = $this->writeBootstrap('blank.php');
        $fixture = str_replace('$this->logger->evictRegion', 'throw new \RuntimeException', file_get_contents($bootstrap));
        file_put_contents($bootstrap, $fixture);
        $tester = new CommandTester((new ArchetypeApplication())->find('l2-cache'));
        foreach (['--evict-entity-region', '--evict-collection-region', '--evict-query-region'] as $option) {
            self::assertSame(2, $tester->execute([
                '--bootstrap' => $bootstrap, '--bootstrap-policy' => 'any', '--evict-all' => true, $option => [' '],
            ]));
            self::assertStringContainsString("Expected a non-empty name for {$option}", $tester->getDisplay());
        }
    }

    public function testNumericMapperAndRegionNamesRemainStrings(): void
    {
        $file = $this->writeBootstrap('numeric.php');
        file_put_contents($file, str_replace(["'users' =>", 'users.list'], ["'0' =>", '0'], file_get_contents($file)));
        $tester = new CommandTester((new ArchetypeApplication())->find('l2-cache'));
        self::assertSame(0, $tester->execute([
            '--bootstrap' => $file, '--bootstrap-policy' => 'any',
            '--mapper' => ['0'], '--evict-query-region' => ['0', ' 0 '], '--json' => true,
        ]));
        $report = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['0'], $report['caches']['selected']);
        self::assertSame([['kind' => 'query-region', 'target' => '0']], $report['actions']);
        self::assertSame(1, $report['summary']['regions']['0']['regionEvictions']);
        self::assertSame(1, $report['summary']['totals']['regionEvictions']);
    }

    public function testJsonKeepsARegionMapEvenIfTheOnlyRegionIsZeroOrThereAreNoRegions(): void
    {
        $tester = new CommandTester((new ArchetypeApplication())->find('l2-cache'));
        foreach ([["return ['0'];", [0]], ['return [];', []]] as $index => [$regions, $keys]) {
            $file = $this->writeBootstrap("regions-{$index}.php");
            $source = str_replace(["return ['users.list'];", "return ['users.entity'];"], $regions, file_get_contents($file));
            file_put_contents($file, $source);
            self::assertSame(0, $tester->execute([
                '--bootstrap' => $file, '--bootstrap-policy' => 'any', '--mapper' => ['users'], '--json' => true,
            ]));
            $report = json_decode($tester->getDisplay(), flags: JSON_THROW_ON_ERROR);
            self::assertIsObject($report->summary->regions);
            self::assertSame($keys, array_keys((array)$report->summary->regions));
        }
    }

    /** @group security */
    public function testMissingFilesAndUnresolvableRootsKeepTheirCommandSpecificContracts(): void
    {
        $root = $this->mkdirPath('repo');
        $xml = $root . '/mapper.xml';
        file_put_contents($xml, '<mapper namespace="Example"/>');
        $missing = $root . '/absent.php';
        self::assertTrue((new MappingLoader($root))->open(new MappingOptions([$xml], autoloadPath: $missing))->hasXml());
        try {
            (new L2CacheTool($root))->execute(new L2CacheOptions($missing));
            self::fail('The bootstrap must exist');
        } catch (ToolException $error) {
            self::assertSame(2, $error->exitCode());
            self::assertStringContainsString('Failed to resolve bootstrap file', $error->getMessage());
        }

        $file = $this->writeBootstrap('present.php');
        foreach ([$missing, $xml] as $invalidRoot) {
            $autoload = static fn() => (new MappingLoader($invalidRoot))->open(new MappingOptions([$xml], autoloadPath: $file));
            $bootstrap = static fn() => (new L2CacheTool($invalidRoot))->execute(new L2CacheOptions($file));
            foreach ([1 => $autoload, 30 => $bootstrap] as $exit => $load) {
                try {
                    $load();
                    self::fail('The project root must resolve to a directory');
                } catch (ToolException $error) {
                    self::assertSame($exit, $error->exitCode());
                    self::assertStringContainsString('Repository root could not be resolved', $error->getMessage());
                }
            }
        }
        self::assertNotContains(realpath($file), get_included_files());
    }

    /** @group security */
    public function testAutoloadAndBootstrapUseTheSameResolvedRootAndKeepTheirExitCodes(): void
    {
        $root = realpath($this->mkdirPath('repo'));
        $external = realpath($this->writeBootstrap('external.php'));
        $internal = $root . '/internal.php';
        copy($external, $internal);
        $alias = $root . '/alias.php';
        symlink($external, $alias);
        symlink($internal, $root . '/local.php');
        $xml = $root . '/mapper.xml';
        file_put_contents($xml, '<mapper namespace="Example"/>');
        $autoload = static fn(string $file, string $policy) => (new MappingLoader($root))->open(
            new MappingOptions([$xml], autoloadPath: $file, autoloadPolicy: $policy),
        );
        $bootstrap = static fn(string $file, string $policy) => (new L2CacheTool($root))->execute(
            new L2CacheOptions($file, bootstrapPolicy: $policy),
        );
        foreach ([[$autoload, 1, '--autoload-policy'], [$bootstrap, 2, '--bootstrap-policy']] as [$load, $code, $option]) {
            foreach ([[$external, 'repo', 'escapes'], [$alias, ' RePo ', 'escapes'], [$internal, 'bad', $option]] as [$file, $policy, $message]) {
                try {
                    $load($file, $policy);
                    self::fail("Accepted {$file} under {$option} {$policy}");
                } catch (ToolException $error) {
                    self::assertSame($code, $error->exitCode());
                    self::assertStringContainsString($message, $error->getMessage());
                }
            }
            self::assertNotContains($external, get_included_files());
            self::assertNotContains($internal, get_included_files());
        }
        self::assertTrue($autoload($root . '/local.php', ' RePo ')->hasXml());
        self::assertContains($internal, get_included_files());
        self::assertSame($internal, $bootstrap($root . '/local.php', ' RePo ')->bootstrapPath);
        self::assertTrue($autoload($alias, ' ANY ')->hasXml());
        self::assertContains($external, get_included_files());
        self::assertSame($external, $bootstrap($alias, ' ANY ')->bootstrapPath);
    }

    /** @group security */
    public function testConsoleEscapesControlsAndPreservesLiteralNames(): void
    {
        $name = "users\n<info>app</info>\x1b";
        $file = $this->writeBootstrap('console.php');
        file_put_contents($file, str_replace("'users' =>", var_export($name, true) . ' =>', file_get_contents($file)));
        $tester = new CommandTester((new ArchetypeApplication())->find('l2-cache'));
        $options = ['--bootstrap' => $file, '--bootstrap-policy' => 'any'];
        self::assertSame(0, $tester->execute($options + ['--list' => true]));
        $text = $tester->getDisplay(true);
        self::assertStringContainsString('Selected caches: posts, users\n<info>app</info>', $text);
        self::assertStringContainsString('    - users\n<info>app</info>', $text);
        self::assertStringNotContainsString("\x1b", $text);
        self::assertSame(0, $tester->execute($options + ['--json' => true]));
        $report = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['posts', $name], $report['caches']['selected']);
    }

    public function testInvalidPolicyDiagnosticsKeepTheirCodesAndConsoleByteLimit(): void
    {
        $app = new ArchetypeApplication();
        foreach ([
            ['codegen', '--autoload-policy', ['--in' => ['unused']], 1],
            ['l2-cache', '--bootstrap-policy', ['--bootstrap' => 'unused'], 2],
        ] as [$command, $option, $options, $code]) {
            $tester = new CommandTester($app->find($command));
            $bad = "A\r\nB\0C\x1b" . str_repeat('x', 4200);
            self::assertSame($code, $tester->execute($options + [$option => $bad]));
            $prefix = "Invalid {$option}, expected repo|any (got 'A\\r\\nB\\0C\\x1B";
            self::assertSame(str_pad($prefix, 4096, 'x') . "...\n", $tester->getDisplay(true));

            $prefix = "Invalid {$option}, expected repo|any (got '";
            $value = str_repeat('x', 4095 - strlen($prefix));
            self::assertSame($code, $tester->execute($options + [$option => $value . '🌦']));
            self::assertSame($prefix . $value . "...\n", $tester->getDisplay(true));
        }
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

$factory = new \Archetype\Cache\ArrayL2CacheFactory(new \Archetype\Cache\RegionsConfiguration(120, ['users.list' => 30]));
return new \Archetype\Cache\L2CacheRuntime([
    'users' => $users,
    'posts' => $posts,
], $factory, $logger);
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
