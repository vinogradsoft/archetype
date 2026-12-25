<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenEntityCacheIntegrationTest extends TestCase
{
    public function testEntityCacheSupportIsGeneratedForCachedResultMap(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-entity-cache.xml');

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
        $mapper = new GeneratedClassSource($mapperCode, $mapping->symbols->mapper);
        $registry = new GeneratedClassSource($files[$registryPath], $mapping->symbols->registry);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);

        self::assertStringContainsString('private readonly ?\\Archetype\\Cache\\L2CacheFactory $l2CacheFactory = null', $mapper->publicMethod('__construct'));
        self::assertStringStartsWith(
            'private function l2EntityCachePersister(string $type)',
            $mapper->privateMethod('l2EntityCachePersister')
        );
        $this->assertStringContainsString("'Archetype\\\\Codegen\\\\User\\\\ExampleCrud\\\\User' => [", $mapperCode);
        $this->assertStringContainsString("'usage' => 'nonstrict_read_write'", $mapperCode);
        $this->assertStringContainsString("'region' => 'users.entity'", $mapperCode);
        $this->assertStringContainsString("'idColumns' => [", $mapperCode);
        $this->assertStringContainsString("'discriminatorColumn' => NULL", $mapperCode);
        $this->assertStringContainsString("'versionColumn' => NULL", $mapperCode);
        self::assertStringStartsWith(
            'private function l2EntityCacheBuildEntry(string $type, string $key, string $source, array $row): array',
            $mapper->privateMethod('l2EntityCacheBuildEntry')
        );
        self::assertStringStartsWith(
            'private function l2EntityCacheReadEntryRow(string $type, string $key, ?string $source, mixed $entry): ?array',
            $mapper->privateMethod('l2EntityCacheReadEntryRow')
        );
        foreach (['l2EntityCacheStoreRow', 'l2EntityCacheEvict'] as $method) {
            $body = $mapper->privateMethod($method);
            self::assertStringContainsString('catch (\\Throwable)', $body);
            self::assertStringContainsString('Cache backend failure must not break', $body);
        }
        self::assertStringStartsWith(
            'public function transactionExecutor(string $client): \\Archetype\\Database\\TransactionExecutor',
            $dataAccess->publicMethod('transactionExecutor')
        );

        $getUserBlock = $mapper->publicMethod('getUser');
        $this->assertStringContainsString('$__lookupKey = \Archetype\Mapper\IdentityKey::component($id);', $getUserBlock);
        $this->assertStringContainsString('$__cachedRow = $this->l2EntityCacheLoadRow(\'Archetype\\\\Codegen\\\\User\\\\ExampleCrud\\\\User\', $__lookupKey, \'getUser\');', $getUserBlock);
        $this->assertStringContainsString('$this->l2EntityCacheStoreRow(\'Archetype\\\\Codegen\\\\User\\\\ExampleCrud\\\\User\', $__key, \'getUser\', $row);', $getUserBlock);

        $insertGraphBlock = $mapper->publicMethod('insertUserGraph');
        $this->assertStringContainsString('$__tx = $this->dataAccess->transactionExecutor(\'default\');', $insertGraphBlock);
        $this->assertStringContainsString('$__cacheTx = \\Archetype\\Database\\TransactionScope::activeHooks($__tx);', $insertGraphBlock);
        $this->assertStringContainsString('$__cacheTx->addAfterCommitCallback(function () use ($__key): void {', $insertGraphBlock);
        $this->assertStringNotContainsString('$__cacheRefreshRows = ', $insertGraphBlock);
        $this->assertStringNotContainsString('l2EntityCacheStoreRow(', $insertGraphBlock);
        $this->assertStringContainsString('$this->l2EntityCacheEvict(\'Archetype\\\\Codegen\\\\User\\\\ExampleCrud\\\\User\', $__key);', $insertGraphBlock);

        $updateSelfBlock = $mapper->publicMethod('updateUserSelf');
        $this->assertStringContainsString('$__tx = $this->dataAccess->transactionExecutor(\'default\');', $updateSelfBlock);
        $this->assertStringContainsString('$__cacheTx = \\Archetype\\Database\\TransactionScope::activeHooks($__tx);', $updateSelfBlock);
        $this->assertStringContainsString('$__cacheTx->addAfterCommitCallback(function () use ($__key): void {', $updateSelfBlock);
        $this->assertStringNotContainsString('$__cacheRefreshRows = ', $updateSelfBlock);
        $this->assertStringNotContainsString('l2EntityCacheStoreRow(', $updateSelfBlock);
        $this->assertStringContainsString('$this->l2EntityCacheEvict(\'Archetype\\\\Codegen\\\\User\\\\ExampleCrud\\\\User\', $__key);', $updateSelfBlock);

        $deleteGraphBlock = $mapper->publicMethod('deleteUserGraph');
        $this->assertStringContainsString('$this->context->invalidateWrite(\'Archetype\\\\Codegen\\\\User\\\\ExampleCrud\\\\User\', $__key, $__tx);', $deleteGraphBlock);

        $this->assertStringContainsString(
            'return new ExampleCrudMapper($dataAccess, $objectConstructor, $context, $l2CacheFactory, $l2CacheLogger);',
            $registry->publicMethod('create'),
        );
    }

    public function testMapperWithoutResultMapCacheDoesNotGenerateEntityCacheSupport(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/resultmap/resultmap-crud-links.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleCrud/ExampleCrudMapper.php';
        $registryPath = 'Archetype/Codegen/User/ExampleCrud/ExampleCrudRegistry.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $this->assertArrayHasKey($registryPath, $files);

        $mapperCode = $files[$mapperPath];
        $registry = new GeneratedClassSource($files[$registryPath], $mapping->symbols->registry);

        $this->assertStringNotContainsString('l2EntityCachePersister', $mapperCode);
        $this->assertStringNotContainsString('l2EntityCacheLoadRow', $mapperCode);
        $this->assertStringContainsString(
            'return new ExampleCrudMapper($dataAccess, $objectConstructor, $context);',
            $registry->publicMethod('create'),
        );
    }

    public function testCompositeIdCacheMetadataContainsAllIdColumns(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-composite-id-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Composite/ExampleComposite/ExampleCompositeMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];
        $mapper = new GeneratedClassSource($mapperCode, $mapping->symbols->mapper);

        $this->assertStringContainsString("'usage' => 'nonstrict_read_write'", $mapperCode);
        $this->assertStringContainsString("'region' => 'order-lines.entity'", $mapperCode);
        $this->assertStringContainsString("'idColumns' => [", $mapperCode);
        $this->assertStringContainsString("0 => 'line_id'", $mapperCode);
        $this->assertStringContainsString("1 => 'order_id'", $mapperCode);
        $this->assertStringContainsString("'discriminatorColumn' => NULL", $mapperCode);
        $this->assertStringContainsString("'versionColumn' => NULL", $mapperCode);

        $getOrderLineBlock = $mapper->publicMethod('getOrderLine');
        $this->assertStringContainsString('$__lookupKey = \Archetype\Mapper\IdentityKey::encode([$lineId, $orderId]);', $getOrderLineBlock);

        $updateSelfBlock = $mapper->publicMethod('updateOrderLineSelf');
        $this->assertStringContainsString('$__tx = $this->dataAccess->transactionExecutor(\'default\');', $updateSelfBlock);
        $this->assertStringContainsString('$__cacheTx = \\Archetype\\Database\\TransactionScope::activeHooks($__tx);', $updateSelfBlock);
        $this->assertStringContainsString('$__cacheTx->addAfterCommitCallback(function () use ($__key): void {', $updateSelfBlock);
        $this->assertStringNotContainsString('$__cacheRefreshRows = ', $updateSelfBlock);
        $this->assertStringNotContainsString('l2EntityCacheStoreRow(', $updateSelfBlock);
        $this->assertStringContainsString('$this->l2EntityCacheEvict(\'Archetype\\\\Codegen\\\\Composite\\\\ExampleComposite\\\\OrderLine\', $__key);', $updateSelfBlock);
    }

    public function testDiscriminatorCacheMetadataContainsDiscriminatorColumn(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-sti-cache.xml');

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
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-optimistic-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleOptimistic/ExampleOptimisticMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];
        $mapper = new GeneratedClassSource($mapperCode, $mapping->symbols->mapper);

        $this->assertStringContainsString("'usage' => 'read_write'", $mapperCode);
        $this->assertStringContainsString("'region' => 'users.optimistic.entity'", $mapperCode);
        $this->assertStringContainsString("'versionColumn' => 'version'", $mapperCode);

        $updateSelfBlock = $mapper->publicMethod('updateUserSelf');
        $this->assertStringContainsString('$__tx = $this->dataAccess->transactionExecutor(\'default\');', $updateSelfBlock);
        $this->assertStringContainsString('$__cacheTx = \\Archetype\\Database\\TransactionScope::activeHooks($__tx);', $updateSelfBlock);
        $this->assertStringContainsString('$__cacheTx->addAfterCommitCallback(function () use ($__key): void {', $updateSelfBlock);
        $this->assertStringNotContainsString('$__cacheRefreshRows = ', $updateSelfBlock);
        $this->assertStringNotContainsString('l2EntityCacheStoreRow(', $updateSelfBlock);
        $this->assertStringContainsString('$this->l2EntityCacheEvict(\'Archetype\\\\Codegen\\\\User\\\\ExampleOptimistic\\\\User\', $__key);', $updateSelfBlock);
    }

    public function testReadWriteCacheUsesRefreshStoreAfterCommitWhenSafeIdSelectExists(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-entity-cache-readwrite.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleCrudRw/ExampleCrudRwMapper.php';
        $dataAccessPath = 'Archetype/Codegen/User/ExampleCrudRw/ExampleCrudRwDataAccess.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $this->assertArrayHasKey($dataAccessPath, $files);

        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);
        self::assertStringStartsWith(
            'public function transactionExecutor(string $client): \\Archetype\\Database\\TransactionExecutor',
            $dataAccess->publicMethod('transactionExecutor')
        );

        $updateSelfBlock = $mapper->publicMethod('updateUserSelf');
        $this->assertStringContainsString('$__tx = $this->dataAccess->transactionExecutor(\'default\');', $updateSelfBlock);
        $this->assertStringContainsString('$__cacheTx = \\Archetype\\Database\\TransactionScope::activeHooks($__tx);', $updateSelfBlock);
        $this->assertStringContainsString('$__cacheArg0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($entity, \'id\');', $updateSelfBlock);
        $this->assertStringContainsString('$__cacheTx->addAfterCommitCallback(function () use ($__key, $__cacheArg0, $__tx): void {', $updateSelfBlock);
        $this->assertStringContainsString('$__cacheRefreshRows = $__tx->getLevel() === 0 ? $this->dataAccess->getUser($__cacheArg0) : [];', $updateSelfBlock);
        $this->assertStringContainsString('$this->l2EntityCacheStoreRow(\'Archetype\\\\Codegen\\\\User\\\\ExampleCrudRw\\\\User\', $__key, \'getUser\', $__cacheRefreshRow);', $updateSelfBlock);
    }
}
