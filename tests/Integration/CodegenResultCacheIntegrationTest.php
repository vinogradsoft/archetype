<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenResultCacheIntegrationTest extends TestCase
{
    public function testResultCacheTtlIsGeneratedForStaticAndDynamicSelects(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);

        self::assertStringContainsString('new \Archetype\Cache\QueryResultCache(', $dataAccess->publicMethod('queryCache'));
        $staticBlock = $dataAccess->publicMethod('getUserCached');
        $this->assertStringContainsString(
            '$this->queryCache()->select($client, \'default\', $sql, $bind, \'Archetype\\\\Codegen\\\\User\\\\ExampleUser\', read: true, ttl: 30);',
            $staticBlock
        );

        $dynamicBlock = $dataAccess->publicMethod('findUsersCached');
        $this->assertStringContainsString(
            '$this->queryCache()->select($client, \'default\', $sql, $bind, \'users.list\', read: true, ttl: 20);',
            $dynamicBlock
        );

        $updateBlock = $dataAccess->publicMethod('renameUser');
        $this->assertStringContainsString('$this->queryCache()->beforeWrite($client->getTransactionManager());', $updateBlock);

        self::assertStringContainsString('} finally {', $updateBlock);
        self::assertStringContainsString('$__finishInvalidation?->__invoke();', $updateBlock);
        self::assertLessThan(strpos($updateBlock, '$client->update('), strpos($updateBlock, '->beforeWrite('));
        self::assertGreaterThan(strpos($updateBlock, '$client->update('), strpos($updateBlock, '->__invoke('));

        $updateWithoutEvictBlock = $dataAccess->publicMethod('renameUserWithoutEvict');
        $this->assertStringNotContainsString('queryCache()', $updateWithoutEvictBlock);

        $updateRegionOnlyBlock = $dataAccess->publicMethod('renameUserListRegionOnly');
        $this->assertStringContainsString('$this->queryCache()->beforeWrite($client->getTransactionManager(), [\'users.list\']);', $updateRegionOnlyBlock);
    }
}
