<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenResultCacheIntegrationTest extends TestCase
{
    public function testResultCacheTtlIsGeneratedForStaticAndDynamicSelects(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $code = $files[$dataAccessPath];

        $this->assertStringContainsString('new \Archetype\Cache\QueryResultCache(', $code);
        $staticBlock = $this->extractMethodBlock($code, 'getUserCached');
        $this->assertStringContainsString(
            '$this->queryCache()->select($client, \'default\', $sql, $bind, \'Archetype\\\\Codegen\\\\User\\\\ExampleUser\', read: true, ttl: 30);',
            $staticBlock
        );

        $dynamicBlock = $this->extractMethodBlock($code, 'findUsersCached');
        $this->assertStringContainsString(
            '$this->queryCache()->select($client, \'default\', $sql, $bind, \'users.list\', read: true, ttl: 20);',
            $dynamicBlock
        );

        $updateBlock = $this->extractMethodBlock($code, 'renameUser');
        $this->assertStringContainsString('$this->queryCache()->invalidate($__cacheTx);', $updateBlock);

        $updateWithoutEvictBlock = $this->extractMethodBlock($code, 'renameUserWithoutEvict');
        $this->assertStringNotContainsString('queryCache()->invalidate', $updateWithoutEvictBlock);

        $updateRegionOnlyBlock = $this->extractMethodBlock($code, 'renameUserListRegionOnly');
        $this->assertStringContainsString('$this->queryCache()->invalidate($__cacheTx, [\'users.list\']);', $updateRegionOnlyBlock);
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
