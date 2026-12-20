<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenEntityCacheIntegrationTest extends TestCase
{
    public function testEntityCacheSupportIsGeneratedForCachedResultMap(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-entity-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleCrud/ExampleCrudMapper.php';
        $registryPath = 'Archetype/Codegen/User/ExampleCrud/ExampleCrudRegistry.php';
        $dataAccessPath = 'Archetype/Codegen/User/ExampleCrud/ExampleCrudDataAccess.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $this->assertArrayHasKey($registryPath, $files);
        $this->assertArrayHasKey($dataAccessPath, $files);

        $mapperCode = $files[$mapperPath];
        $registryCode = $files[$registryPath];
        $dataAccessCode = $files[$dataAccessPath];

        $this->assertStringContainsString('private readonly ?\\Archetype\\Cache\\L2CacheFactory $l2CacheFactory = null', $mapperCode);
        $this->assertStringContainsString('private function l2EntityCachePersister(string $type)', $mapperCode);
        $this->assertStringContainsString("'Archetype\\\\Codegen\\\\User\\\\ExampleCrud\\\\User' => [", $mapperCode);
        $this->assertStringContainsString("'usage' => 'nonstrict_read_write'", $mapperCode);
        $this->assertStringContainsString("'region' => 'users.entity'", $mapperCode);
        $this->assertStringContainsString("'idColumns' => [", $mapperCode);
        $this->assertStringContainsString("'discriminatorColumn' => NULL", $mapperCode);
        $this->assertStringContainsString("'versionColumn' => NULL", $mapperCode);
        $this->assertStringContainsString('private function l2EntityCacheBuildEntry(string $type, string $key, array $row): array', $mapperCode);
        $this->assertStringContainsString('private function l2EntityCacheReadEntryRow(string $type, string $key, mixed $entry): ?array', $mapperCode);
        $this->assertStringContainsString('catch (\\Throwable)', $mapperCode);
        $this->assertStringContainsString('Cache backend failure must not break', $mapperCode);
        $this->assertStringContainsString('public function transactionExecutor(string $client): \\Archetype\\Database\\TransactionExecutor', $dataAccessCode);

        $getUserBlock = $this->extractMethodBlock($mapperCode, 'getUser');
        $this->assertStringContainsString('$__lookupKey = ($id !== null && $id !== \'\' && $id !== 0) ? ((string)$id) : null;', $getUserBlock);
        $this->assertStringContainsString('$__cachedRow = $this->l2EntityCacheLoadRow(\'Archetype\\\\Codegen\\\\User\\\\ExampleCrud\\\\User\', $__lookupKey);', $getUserBlock);
        $this->assertStringContainsString('$this->l2EntityCacheStoreRow(\'Archetype\\\\Codegen\\\\User\\\\ExampleCrud\\\\User\', $__key, $row);', $getUserBlock);

        $insertGraphBlock = $this->extractMethodBlock($mapperCode, 'insertUserGraph');
        $this->assertStringContainsString('$__cacheTx = $this->dataAccess->transactionExecutor(\'default\');', $insertGraphBlock);
        $this->assertStringContainsString('$__cacheTx->addAfterCommitCallback(function () use ($__key): void {', $insertGraphBlock);
        $this->assertStringNotContainsString('$__cacheRefreshRows = $this->dataAccess->', $insertGraphBlock);
        $this->assertStringNotContainsString('l2EntityCacheStoreRow(', $insertGraphBlock);
        $this->assertStringContainsString('$this->l2EntityCacheEvict(\'Archetype\\\\Codegen\\\\User\\\\ExampleCrud\\\\User\', $__key);', $insertGraphBlock);

        $updateSelfBlock = $this->extractMethodBlock($mapperCode, 'updateUserSelf');
        $this->assertStringContainsString('$__cacheTx = $this->dataAccess->transactionExecutor(\'default\');', $updateSelfBlock);
        $this->assertStringContainsString('$__cacheTx->addAfterCommitCallback(function () use ($__key): void {', $updateSelfBlock);
        $this->assertStringNotContainsString('$__cacheRefreshRows = $this->dataAccess->', $updateSelfBlock);
        $this->assertStringNotContainsString('l2EntityCacheStoreRow(', $updateSelfBlock);
        $this->assertStringContainsString('$this->l2EntityCacheEvict(\'Archetype\\\\Codegen\\\\User\\\\ExampleCrud\\\\User\', $__key);', $updateSelfBlock);

        $deleteGraphBlock = $this->extractMethodBlock($mapperCode, 'deleteUserGraph');
        $this->assertStringContainsString('$this->l2EntityCacheEvict(\'Archetype\\\\Codegen\\\\User\\\\ExampleCrud\\\\User\', $__key);', $deleteGraphBlock);

        $this->assertStringContainsString(
            'return new ExampleCrudMapper($dataAccess, $objectConstructor, $context, $l2CacheFactory, $l2CacheLogger);',
            $registryCode,
        );
    }

    public function testMapperWithoutResultMapCacheDoesNotGenerateEntityCacheSupport(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/resultmap/resultmap-crud-links.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleCrud/ExampleCrudMapper.php';
        $registryPath = 'Archetype/Codegen/User/ExampleCrud/ExampleCrudRegistry.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $this->assertArrayHasKey($registryPath, $files);

        $mapperCode = $files[$mapperPath];
        $registryCode = $files[$registryPath];

        $this->assertStringNotContainsString('l2EntityCachePersister', $mapperCode);
        $this->assertStringNotContainsString('l2EntityCacheLoadRow', $mapperCode);
        $this->assertStringContainsString(
            'return new ExampleCrudMapper($dataAccess, $objectConstructor, $context);',
            $registryCode,
        );
    }

    public function testCompositeIdCacheMetadataContainsAllIdColumns(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-composite-id-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Composite/ExampleComposite/ExampleCompositeMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $this->assertStringContainsString("'usage' => 'nonstrict_read_write'", $mapperCode);
        $this->assertStringContainsString("'region' => 'order-lines.entity'", $mapperCode);
        $this->assertStringContainsString("'idColumns' => [", $mapperCode);
        $this->assertStringContainsString("0 => 'order_id'", $mapperCode);
        $this->assertStringContainsString("1 => 'line_id'", $mapperCode);
        $this->assertStringContainsString("'discriminatorColumn' => NULL", $mapperCode);
        $this->assertStringContainsString("'versionColumn' => NULL", $mapperCode);

        $getOrderLineBlock = $this->extractMethodBlock($mapperCode, 'getOrderLine');
        $this->assertStringContainsString('$__lookupKey = \Archetype\Mapper\IdentityKey::encode([$orderId, $lineId]);', $getOrderLineBlock);

        $updateSelfBlock = $this->extractMethodBlock($mapperCode, 'updateOrderLineSelf');
        $this->assertStringContainsString('$__cacheTx = $this->dataAccess->transactionExecutor(\'default\');', $updateSelfBlock);
        $this->assertStringContainsString('$__cacheTx->addAfterCommitCallback(function () use ($__key): void {', $updateSelfBlock);
        $this->assertStringNotContainsString('$__cacheRefreshRows = $this->dataAccess->', $updateSelfBlock);
        $this->assertStringNotContainsString('l2EntityCacheStoreRow(', $updateSelfBlock);
        $this->assertStringContainsString('$this->l2EntityCacheEvict(\'Archetype\\\\Codegen\\\\Composite\\\\ExampleComposite\\\\OrderLine\', $__key);', $updateSelfBlock);
    }

    public function testDiscriminatorCacheMetadataContainsDiscriminatorColumn(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-sti-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Sti/ExampleSti/ExampleStiMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $this->assertStringContainsString("'usage' => 'read_only'", $mapperCode);
        $this->assertStringContainsString("'region' => 'animals.entity'", $mapperCode);
        $this->assertStringContainsString("'discriminatorColumn' => 'type'", $mapperCode);
    }

    public function testOptimisticLockCacheMetadataContainsVersionColumn(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-optimistic-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleOptimistic/ExampleOptimisticMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $this->assertStringContainsString("'usage' => 'read_write'", $mapperCode);
        $this->assertStringContainsString("'region' => 'users.optimistic.entity'", $mapperCode);
        $this->assertStringContainsString("'versionColumn' => 'version'", $mapperCode);

        $updateSelfBlock = $this->extractMethodBlock($mapperCode, 'updateUserSelf');
        $this->assertStringContainsString('$__cacheTx = $this->dataAccess->transactionExecutor(\'default\');', $updateSelfBlock);
        $this->assertStringContainsString('$__cacheTx->addAfterCommitCallback(function () use ($__key): void {', $updateSelfBlock);
        $this->assertStringNotContainsString('$__cacheRefreshRows = $this->dataAccess->', $updateSelfBlock);
        $this->assertStringNotContainsString('l2EntityCacheStoreRow(', $updateSelfBlock);
        $this->assertStringContainsString('$this->l2EntityCacheEvict(\'Archetype\\\\Codegen\\\\User\\\\ExampleOptimistic\\\\User\', $__key);', $updateSelfBlock);
    }

    public function testReadWriteCacheUsesRefreshStoreAfterCommitWhenSafeIdSelectExists(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-entity-cache-readwrite.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleCrudRw/ExampleCrudRwMapper.php';
        $dataAccessPath = 'Archetype/Codegen/User/ExampleCrudRw/ExampleCrudRwDataAccess.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $this->assertArrayHasKey($dataAccessPath, $files);

        $mapperCode = $files[$mapperPath];
        $dataAccessCode = $files[$dataAccessPath];
        $this->assertStringContainsString('public function transactionExecutor(string $client): \\Archetype\\Database\\TransactionExecutor', $dataAccessCode);

        $updateSelfBlock = $this->extractMethodBlock($mapperCode, 'updateUserSelf');
        $this->assertStringContainsString('$__cacheTx = $this->dataAccess->transactionExecutor(\'default\');', $updateSelfBlock);
        $this->assertStringContainsString('$__cacheArg0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($entity, \'id\');', $updateSelfBlock);
        $this->assertStringContainsString('$__cacheTx->addAfterCommitCallback(function () use ($__key, $__cacheArg0): void {', $updateSelfBlock);
        $this->assertStringContainsString('$__cacheRefreshRows = $this->dataAccess->getUser($__cacheArg0);', $updateSelfBlock);
        $this->assertStringContainsString('$this->l2EntityCacheStoreRow(\'Archetype\\\\Codegen\\\\User\\\\ExampleCrudRw\\\\User\', $__key, $__cacheRefreshRow);', $updateSelfBlock);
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
