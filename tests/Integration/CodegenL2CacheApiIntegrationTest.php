<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenL2CacheApiIntegrationTest extends TestCase
{
    public function testQueryCacheMapperImplementsPublicL2ApiWithoutMapperL2RuntimeWiring(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-cache.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $mapperPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserMapper.php';
        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $this->assertArrayHasKey($dataAccessPath, $files);

        $mapperCode = $files[$mapperPath];
        $dataAccessCode = $files[$dataAccessPath];

        $this->assertStringContainsString('\\Archetype\\Cache\\L2CacheApi', $mapperCode);
        $this->assertStringNotContainsString('private readonly ?\\Archetype\\Cache\\L2CacheFactory $l2CacheFactory = null', $mapperCode);
        $this->assertStringContainsString('public function l2QueryCacheRegions(): array', $dataAccessCode);
        $this->assertStringContainsString('public function l2EvictQueryRegions(?array $regions = null): void', $dataAccessCode);

        $queryRegionsBlock = $this->extractMethodBlock($mapperCode, 'queryCacheRegions');
        $this->assertStringContainsString('return $this->dataAccess->l2QueryCacheRegions();', $queryRegionsBlock);

        $evictQueryRegionsBlock = $this->extractMethodBlock($mapperCode, 'evictQueryRegions');
        $this->assertStringContainsString('$this->dataAccess->l2EvictQueryRegions($regions);', $evictQueryRegionsBlock);

        $containsEntityBlock = $this->extractMethodBlock($mapperCode, 'containsEntity');
        $this->assertStringContainsString('return false;', $containsEntityBlock);

        $entityRegionsBlock = $this->extractMethodBlock($mapperCode, 'entityCacheRegions');
        $this->assertStringContainsString('return [];', $entityRegionsBlock);

        $containsCollectionBlock = $this->extractMethodBlock($mapperCode, 'containsCollection');
        $this->assertStringContainsString('return false;', $containsCollectionBlock);

        $collectionRegionsBlock = $this->extractMethodBlock($mapperCode, 'collectionCacheRegions');
        $this->assertStringContainsString('return [];', $collectionRegionsBlock);

        $evictAllRegionsBlock = $this->extractMethodBlock($mapperCode, 'evictAllRegions');
        $this->assertStringContainsString('$this->evictQueryRegions();', $evictAllRegionsBlock);
    }

    public function testEntityCacheMapperImplementsCanonicalEntityApi(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-entity-cache.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $mapperPath = 'Archetype/Codegen/User/ExampleCrud/ExampleCrudMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);

        $mapperCode = $files[$mapperPath];
        $this->assertStringContainsString('\\Archetype\\Cache\\L2CacheApi', $mapperCode);
        $this->assertStringContainsString('private function l2EntityCacheNormalizeKey(string $type, array|int|string $id): ?string', $mapperCode);
        $this->assertStringContainsString('private function l2EntityCacheEvictAllRegions(): void', $mapperCode);

        $containsEntityBlock = $this->extractMethodBlock($mapperCode, 'containsEntity');
        $this->assertStringContainsString('$type = ltrim($type, \'\\\\\');', $containsEntityBlock);
        $this->assertStringContainsString('$key = $this->l2EntityCacheNormalizeKey($type, $id);', $containsEntityBlock);
        $this->assertStringContainsString('return $this->l2EntityCacheContains($type, $key);', $containsEntityBlock);

        $evictEntityRegionBlock = $this->extractMethodBlock($mapperCode, 'evictEntityRegion');
        $this->assertStringContainsString('$this->l2EntityCacheEvictTypeRegion(ltrim($type, \'\\\\\'));', $evictEntityRegionBlock);

        $entityRegionsBlock = $this->extractMethodBlock($mapperCode, 'entityCacheRegions');
        $this->assertStringContainsString('foreach (self::L2_ENTITY_CACHE_CONFIG as $config) {', $entityRegionsBlock);
        $this->assertStringContainsString('sort($list, SORT_STRING);', $entityRegionsBlock);

        $queryRegionsBlock = $this->extractMethodBlock($mapperCode, 'queryCacheRegions');
        $this->assertStringContainsString('return [];', $queryRegionsBlock);

        $evictAllRegionsBlock = $this->extractMethodBlock($mapperCode, 'evictAllRegions');
        $this->assertStringContainsString('$this->l2EntityCacheEvictAllRegions();', $evictAllRegionsBlock);
    }

    public function testCollectionCacheMapperImplementsCanonicalCollectionApi(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $mapperPath = 'Archetype/Codegen/Post/ExampleNestedCache/ExampleNestedCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);

        $mapperCode = $files[$mapperPath];
        $this->assertStringContainsString('\\Archetype\\Cache\\L2CacheApi', $mapperCode);
        $this->assertStringContainsString("'paramOrder' => [", $mapperCode);
        $this->assertStringContainsString("'postId',", $mapperCode);
        $this->assertStringContainsString('private function l2CollectionCacheNormalizeParams(string $relationId, array $params): ?array', $mapperCode);
        $this->assertStringContainsString('private function l2CollectionCacheEvictAllRegions(): void', $mapperCode);

        $containsCollectionBlock = $this->extractMethodBlock($mapperCode, 'containsCollection');
        $this->assertStringContainsString('$relationId = trim($relationId);', $containsCollectionBlock);
        $this->assertStringContainsString('$key = $this->l2CollectionCacheNormalizeKey($relationId, $params);', $containsCollectionBlock);
        $this->assertStringContainsString('return $this->l2CollectionCacheContains($relationId, $key);', $containsCollectionBlock);

        $evictCollectionBlock = $this->extractMethodBlock($mapperCode, 'evictCollection');
        $this->assertStringContainsString('$this->l2CollectionCacheEvict($relationId, $key);', $evictCollectionBlock);

        $collectionRegionsBlock = $this->extractMethodBlock($mapperCode, 'collectionCacheRegions');
        $this->assertStringContainsString('foreach (self::L2_COLLECTION_CACHE_CONFIG as $config) {', $collectionRegionsBlock);
        $this->assertStringContainsString('sort($list, SORT_STRING);', $collectionRegionsBlock);

        $evictAllRegionsBlock = $this->extractMethodBlock($mapperCode, 'evictAllRegions');
        $this->assertStringContainsString('$this->l2CollectionCacheEvictAllRegions();', $evictAllRegionsBlock);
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
