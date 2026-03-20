<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenResultCacheIntegrationTest extends TestCase
{
    public function testResultCacheTtlIsGeneratedForStaticAndDynamicSelects(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-cache.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $code = $files[$dataAccessPath];

        $this->assertStringContainsString('private array $resultCache = [];', $code);
        $this->assertStringContainsString('private function resultCacheGet(string $region, string $mode, string $key): ?array', $code);
        $this->assertStringContainsString('private function resultCachePut(string $region, string $mode, string $key, int $ttl, array $value): array', $code);
        $this->assertStringContainsString('private function resultCacheResolveTtl(string $region, int $ttl): int', $code);
        $this->assertStringContainsString('getRegionsConfiguration()->getLifetime($region);', $code);
        $this->assertStringContainsString('$effectiveTtl = $this->resultCacheResolveTtl($region, $ttl);', $code);
        $this->assertStringContainsString('private function resultCacheInvalidateQueryRegions(', $code);
        $this->assertStringContainsString('?\\Archetype\\Database\\TransactionExecutor $transaction = null,', $code);
        $this->assertStringContainsString('?array $regions = null', $code);

        $staticBlock = $this->extractMethodBlock($code, 'getUserCached');
        $this->assertStringContainsString('$__cacheKey = $this->resultCacheKey(\'Archetype\\\\Codegen\\\\User\\\\ExampleUser\', $sql, $bind);', $staticBlock);
        $this->assertStringContainsString('$__cached = $this->resultCacheGet(\'Archetype\\\\Codegen\\\\User\\\\ExampleUser\', \'normal\', $__cacheKey);', $staticBlock);
        $this->assertStringContainsString('return $this->resultCachePut(\'Archetype\\\\Codegen\\\\User\\\\ExampleUser\', \'normal\', $__cacheKey, 30, $__rows);', $staticBlock);

        $dynamicBlock = $this->extractMethodBlock($code, 'findUsersCached');
        $this->assertStringContainsString('$__cacheKey = $this->resultCacheKey(\'users.list\', $sql, $bind);', $dynamicBlock);
        $this->assertStringContainsString('$__cached = $this->resultCacheGet(\'users.list\', \'normal\', $__cacheKey);', $dynamicBlock);
        $this->assertStringContainsString('return $this->resultCachePut(\'users.list\', \'normal\', $__cacheKey, 20, $__rows);', $dynamicBlock);

        $updateBlock = $this->extractMethodBlock($code, 'renameUser');
        $this->assertStringContainsString('$this->resultCacheInvalidateQueryRegions($client->getTransactionManager());', $updateBlock);

        $updateWithoutEvictBlock = $this->extractMethodBlock($code, 'renameUserWithoutEvict');
        $this->assertStringNotContainsString('resultCacheInvalidateQueryRegions', $updateWithoutEvictBlock);

        $updateRegionOnlyBlock = $this->extractMethodBlock($code, 'renameUserListRegionOnly');
        $this->assertStringContainsString('$this->resultCacheInvalidateQueryRegions($client->getTransactionManager(), [\'users.list\']);', $updateRegionOnlyBlock);
    }

    private function extractMethodBlock(string $code, string $method): string
    {
        $needle = "public function {$method}";
        $start = strpos($code, $needle);
        if ($start === false) {
            $this->fail("Method not found: {$method}");
        }
        $next = strpos($code, "\n    public function ", $start + strlen($needle));
        if ($next === false) {
            return substr($code, $start);
        }
        return substr($code, $start, $next - $start);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
