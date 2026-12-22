<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenL2CacheApiIntegrationTest extends TestCase
{
    public function testQueryCacheMapperImplementsPublicL2ApiWithoutMapperL2RuntimeWiring(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserMapper.php';
        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $this->assertArrayHasKey($dataAccessPath, $files);

        $mapperCode = $files[$mapperPath];
        $mapper = new GeneratedClassSource($mapperCode, $mapping->symbols->mapper);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);

        $this->assertStringContainsString('\\Archetype\\Cache\\L2CacheApi', $mapperCode);
        $this->assertStringNotContainsString('private readonly ?\\Archetype\\Cache\\L2CacheFactory $l2CacheFactory = null', $mapperCode);
        self::assertStringStartsWith(
            'public function queryCache(): \Archetype\Cache\QueryResultCache',
            $dataAccess->publicMethod('queryCache')
        );

        $queryRegionsBlock = $mapper->publicMethod('queryCacheRegions');
        $this->assertStringContainsString('return $this->dataAccess->queryCache()->regions;', $queryRegionsBlock);

        $evictQueryRegionsBlock = $mapper->publicMethod('evictQueryRegions');
        $this->assertStringContainsString('$this->dataAccess->queryCache()->invalidate(regions: $regions);', $evictQueryRegionsBlock);

        $containsEntityBlock = $mapper->publicMethod('containsEntity');
        $this->assertStringContainsString('return false;', $containsEntityBlock);

        $entityRegionsBlock = $mapper->publicMethod('entityCacheRegions');
        $this->assertStringContainsString('return [];', $entityRegionsBlock);

        $containsCollectionBlock = $mapper->publicMethod('containsCollection');
        $this->assertStringContainsString('return false;', $containsCollectionBlock);

        $collectionRegionsBlock = $mapper->publicMethod('collectionCacheRegions');
        $this->assertStringContainsString('return [];', $collectionRegionsBlock);

        $evictAllRegionsBlock = $mapper->publicMethod('evictAllRegions');
        $this->assertStringContainsString('$this->evictQueryRegions();', $evictAllRegionsBlock);
    }

    public function testEntityCacheMapperImplementsCanonicalEntityApi(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-entity-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleCrud/ExampleCrudMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);

        $mapperCode = $files[$mapperPath];
        $mapper = new GeneratedClassSource($mapperCode, $mapping->symbols->mapper);
        $this->assertStringContainsString('\\Archetype\\Cache\\L2CacheApi', $mapperCode);
        self::assertStringStartsWith(
            'private function l2EntityCacheNormalizeKey(string $type, array|int|string $id): ?string',
            $mapper->privateMethod('l2EntityCacheNormalizeKey')
        );
        self::assertStringStartsWith(
            'private function l2EntityCacheEvictAllRegions(): void',
            $mapper->privateMethod('l2EntityCacheEvictAllRegions')
        );

        $containsEntityBlock = $mapper->publicMethod('containsEntity');
        $this->assertStringContainsString('$type = ltrim($type, \'\\\\\');', $containsEntityBlock);
        $this->assertStringContainsString('$key = $this->l2EntityCacheNormalizeKey($type, $id);', $containsEntityBlock);

        $evictEntityRegionBlock = $mapper->publicMethod('evictEntityRegion');
        $this->assertStringContainsString('$this->l2EntityCacheEvictTypeRegion(ltrim($type, \'\\\\\'));', $evictEntityRegionBlock);

        $entityRegionsBlock = $mapper->publicMethod('entityCacheRegions');
        self::assertStringContainsString("return ['users.entity'];", $entityRegionsBlock);
        self::assertStringNotContainsString('sort(', $entityRegionsBlock);

        $queryRegionsBlock = $mapper->publicMethod('queryCacheRegions');
        $this->assertStringContainsString('return [];', $queryRegionsBlock);

        $evictAllRegionsBlock = $mapper->publicMethod('evictAllRegions');
        $this->assertStringContainsString('$this->l2EntityCacheEvictAllRegions();', $evictAllRegionsBlock);
    }

    public function testCollectionCacheMapperImplementsCanonicalCollectionApi(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleNestedCache/ExampleNestedCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);

        $mapperCode = $files[$mapperPath];
        $mapper = new GeneratedClassSource($mapperCode, $mapping->symbols->mapper);
        $this->assertStringContainsString('\\Archetype\\Cache\\L2CacheApi', $mapperCode);
        $this->assertStringContainsString("'paramOrder' => [", $mapperCode);
        $this->assertStringContainsString("'postId',", $mapperCode);
        self::assertStringStartsWith(
            'private function l2CollectionCacheNormalizeKey(string $relationId, array $params): ?string',
            $mapper->privateMethod('l2CollectionCacheNormalizeKey')
        );
        self::assertStringStartsWith(
            'private function l2CollectionCacheEvictAllRegions(): void',
            $mapper->privateMethod('l2CollectionCacheEvictAllRegions')
        );

        $containsCollectionBlock = $mapper->publicMethod('containsCollection');
        $this->assertStringContainsString('$relationId = trim($relationId);', $containsCollectionBlock);
        $this->assertStringContainsString('$key = $this->l2CollectionCacheNormalizeKey($relationId, $params);', $containsCollectionBlock);

        $evictCollectionBlock = $mapper->publicMethod('evictCollection');
        $this->assertStringContainsString('$this->l2CollectionCacheEvict($relationId, $key);', $evictCollectionBlock);

        $collectionRegionsBlock = $mapper->publicMethod('collectionCacheRegions');
        self::assertStringContainsString("return ['posts.comments'];", $collectionRegionsBlock);
        self::assertStringNotContainsString('sort(', $collectionRegionsBlock);

        $evictAllRegionsBlock = $mapper->publicMethod('evictAllRegions');
        $this->assertStringContainsString('$this->l2CollectionCacheEvictAllRegions();', $evictAllRegionsBlock);
    }
}
