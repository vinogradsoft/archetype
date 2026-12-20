<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenCollectionCacheIntegrationTest extends TestCase
{
    public function testReadOnlySelectCollectionGeneratesL2ReadThrough(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleNestedCache/ExampleNestedCacheMapper.php';
        $registryPath = 'Archetype/Codegen/Post/ExampleNestedCache/ExampleNestedCacheRegistry.php';
        $dataAccessPath = 'Archetype/Codegen/Post/ExampleNestedCache/ExampleNestedCacheDataAccess.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $this->assertArrayHasKey($registryPath, $files);
        $this->assertArrayHasKey($dataAccessPath, $files);

        $mapperCode = $files[$mapperPath];
        $registryCode = $files[$registryPath];
        $dataAccessCode = $files[$dataAccessPath];

        $this->assertStringContainsString('private readonly ?\\Archetype\\Cache\\L2CacheFactory $l2CacheFactory = null', $mapperCode);
        $this->assertStringContainsString('private function l2CollectionCachePersister(string $relationId)', $mapperCode);
        $this->assertStringContainsString("'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments' => [", $mapperCode);
        $this->assertStringContainsString("'usage' => 'read_only'", $mapperCode);
        $this->assertStringContainsString("'region' => 'posts.comments'", $mapperCode);
        foreach (['L2_COLLECTION_CACHE_OWNER_RELATIONS', 'L2_COLLECTION_CACHE_TARGET_RELATIONS',
            'l2CollectionCacheOwnerRelationIds', 'l2CollectionCacheTargetRelationIds'] as $unused) {
            self::assertStringNotContainsString($unused, $mapperCode);
        }
        $relation = \Archetype\Codegen\Post\ExampleNestedCache\Post::class . '::comments';
        self::assertSame($relation, $mapping->dml('updatePost')->direct->owners[0]->relationId);
        self::assertSame($relation, $mapping->dml('updateComment')->direct->targets[0]->relationId);
        self::assertStringContainsString('private function l2CollectionCacheEvict(string $relationId, ?string $key): void', $mapperCode);
        $this->assertStringContainsString(
            'public function transactionExecutor(string $client): \\Archetype\\Database\\TransactionExecutor',
            $dataAccessCode
        );

        $findPostsBlock = $this->extractMethodBlock($mapperCode, 'findPostsByUser');
        $this->assertStringContainsString(
            '$this->l2CollectionCacheKey(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments\'',
            $findPostsBlock
        );
        $this->assertStringContainsString('$this->l2CollectionCacheLoadRows(', $findPostsBlock);
        $this->assertStringContainsString('$this->dataAccess->findCommentsByPost(', $findPostsBlock);
        $this->assertStringContainsString('$this->l2CollectionCacheStoreRows(', $findPostsBlock);
        $this->assertStringContainsString('foreach ($__relData as $__itemRow)', $findPostsBlock);
        $this->assertStringContainsString('$this->hydrateFindCommentsByPostResult($__itemRow, $__relTx)', $findPostsBlock);
        $comments = $this->extractMethodBlock($mapperCode, 'findCommentsByPost');
        $this->assertStringContainsString('private function hydrateFindCommentsByPostResult(', $comments);
        $this->assertStringContainsString('$this->objectConstructor->buildForComment(', $comments);
        $this->assertStringContainsString("'postId' =>", $findPostsBlock);
        $this->assertStringNotContainsString("'post_id' =>", $findPostsBlock);

        $updatePostBlock = $this->extractMethodBlock($mapperCode, 'updatePostSelf');
        $this->assertStringContainsString('$__cacheTx = $this->dataAccess->transactionExecutor(\'default\');', $updatePostBlock);
        $this->assertStringContainsString('$__collectionSnapshot = $this->snapshotStore->get(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post\', $__key);', $updatePostBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments\', $__colCacheKey1);',
            $updatePostBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updatePostBlock);
        $this->assertStringContainsString(
            'function () use ($__colCacheKey1, $__colCacheOldKey1): void {',
            $updatePostBlock
        );

        $directUpdatePostBlock = $this->extractMethodBlock($mapperCode, 'updatePost');
        $this->assertStringContainsString('$__targetSnapshot1 = $__targetKey1 !== null ? $this->snapshotStore->get(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post\', $__targetKey1) : null;', $directUpdatePostBlock);
        $this->assertStringContainsString('$__colCacheOwnerArg1_0 = ($post->id ?? null);', $directUpdatePostBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments\', $__colCacheKey1);',
            $directUpdatePostBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $directUpdatePostBlock);

        $updateCommentBlock = $this->extractMethodBlock($mapperCode, 'updateCommentSelf');
        $this->assertStringContainsString('$__cacheTx = $this->dataAccess->transactionExecutor(\'default\');', $updateCommentBlock);
        $this->assertStringContainsString('$__collectionSnapshot = $this->snapshotStore->get(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Comment\', $__key);', $updateCommentBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments\', $__colCacheKey1);',
            $updateCommentBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictTargetRegions(', $updateCommentBlock);

        $directUpdateCommentBlock = $this->extractMethodBlock($mapperCode, 'updateComment');
        $this->assertStringContainsString('$__targetSnapshot1 = $__targetKey1 !== null ? $this->snapshotStore->get(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Comment\', $__targetKey1) : null;', $directUpdateCommentBlock);
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = ($comment->postId ?? null);', $directUpdateCommentBlock);
        $this->assertStringContainsString('$__colCacheTargetOldArg1_0 = (is_array($__targetSnapshot1) && array_key_exists(\'postId\', $__targetSnapshot1) ? $__targetSnapshot1[\'postId\'] : (is_array($__targetSnapshot1) && array_key_exists(\'post_id\', $__targetSnapshot1) ? $__targetSnapshot1[\'post_id\'] : null));', $directUpdateCommentBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments\', $__colCacheKey1);',
            $directUpdateCommentBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictTargetRegions(', $directUpdateCommentBlock);

        $deleteCommentBlock = $this->extractMethodBlock($mapperCode, 'deleteCommentGraph');
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments\', $__colCacheKey1);',
            $deleteCommentBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictTargetRegions(', $deleteCommentBlock);

        $directDeleteCommentBlock = $this->extractMethodBlock($mapperCode, 'deleteComment');
        $this->assertStringNotContainsString('$__targetSnapshot1', $directDeleteCommentBlock);
        $this->assertStringContainsString('$__colCacheTargetLookupOldArg1_0 = ', $directDeleteCommentBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments\', $__colCacheKey1);',
            $directDeleteCommentBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictTargetRegions(', $directDeleteCommentBlock);

        $deletePostBlock = $this->extractMethodBlock($mapperCode, 'deletePostGraph');
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments\', $__colCacheKey1);',
            $deletePostBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictOwnerRegions(', $deletePostBlock);

        $directDeletePostBlock = $this->extractMethodBlock($mapperCode, 'deletePost');
        $this->assertStringContainsString('$__colCacheOwnerArg1_0 = $id;', $directDeletePostBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments\', $__colCacheKey1);',
            $directDeletePostBlock
        );

        $this->assertStringContainsString(
            'return new ExampleNestedCacheMapper($dataAccess, $objectConstructor, $context, $l2CacheFactory, $l2CacheLogger);',
            $registryCode
        );
    }

    public function testLazyReadOnlySelectCollectionUsesL2ReadThrough(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-lazy.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleLazyCollectionCache/ExampleLazyCollectionCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $lazyBlock = $this->extractMethodBlock($mapperCode, 'loadComments');
        $this->assertStringContainsString(
            '$this->l2CollectionCacheKey(\'Archetype\\\\Codegen\\\\Post\\\\ExampleLazyCollectionCache\\\\Post::comments\'',
            $lazyBlock
        );
        $this->assertStringContainsString('$this->l2CollectionCacheLoadRows(', $lazyBlock);
        $this->assertStringContainsString('$this->dataAccess->findCommentsByPost(', $lazyBlock);
        $this->assertStringContainsString('$this->l2CollectionCacheStoreRows(', $lazyBlock);
    }

    public function testReadWriteSelectCollectionAlsoGeneratesL2ReadThrough(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-readwrite.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleNestedCache/ExampleNestedCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $this->assertStringContainsString("'usage' => 'read_write'", $mapperCode);
        $this->assertStringContainsString("'region' => 'posts.comments.rw'", $mapperCode);

        $findPostsBlock = $this->extractMethodBlock($mapperCode, 'findPostsByUser');
        $this->assertStringContainsString(
            '$this->l2CollectionCacheKey(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments\'',
            $findPostsBlock
        );
        $this->assertStringContainsString('$this->l2CollectionCacheLoadRows(', $findPostsBlock);
        $this->assertStringContainsString('$this->dataAccess->findCommentsByPost(', $findPostsBlock);
        $this->assertStringContainsString('$this->l2CollectionCacheStoreRows(', $findPostsBlock);
    }

    public function testNestedTargetSelectRelationsGenerateCachedHydrationPath(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-target-select.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleTargetSelectCollectionCache/ExampleTargetSelectCollectionCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $findPostsBlock = $this->extractMethodBlock($mapperCode, 'findPostsByUser');
        $this->assertStringContainsString('$this->l2CollectionCacheLoadRows(', $findPostsBlock);
        $this->assertStringContainsString('$this->l2CollectionCacheStoreRows(', $findPostsBlock);
        $this->assertStringContainsString('$this->hydrateFindCommentsByPostResult($__relData)', $findPostsBlock);
        $comments = $this->extractMethodBlock($mapperCode, 'findCommentsByPost');
        $this->assertStringContainsString('$this->findUserById(', $comments);
        $this->assertStringNotContainsString('$this->findUserById(', $findPostsBlock);
    }

    public function testDirectTargetCrudUsesWriteMapWhenTargetResultMapHasNoOwnerKey(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-write-map.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleWriteMapCache/ExampleWriteMapCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $insertBlock = $this->extractMethodBlock($mapperCode, 'insertComment');
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($comment, \'postId\');', $insertBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleWriteMapCache\\\\Post::comments\', $__colCacheKey1);',
            $insertBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $insertBlock);

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updateComment');
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($comment, \'postId\');', $updateBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleWriteMapCache\\\\Post::comments\', $__colCacheKey1);',
            $updateBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $deleteBlock = $this->extractMethodBlock($mapperCode, 'deleteComment');
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($comment, \'postId\');', $deleteBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleWriteMapCache\\\\Post::comments\', $__colCacheKey1);',
            $deleteBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $deleteBlock);

        $updateSelfBlock = $this->extractMethodBlock($mapperCode, 'updateCommentSelf');
        $this->assertStringNotContainsString('$__collectionSnapshot', $updateSelfBlock);
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($entity, \'postId\');', $updateSelfBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleWriteMapCache\\\\Post::comments\', $__colCacheKey1);',
            $updateSelfBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateSelfBlock);

        $deleteGraphBlock = $this->extractMethodBlock($mapperCode, 'deleteCommentGraph');
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($entity, \'postId\');', $deleteGraphBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleWriteMapCache\\\\Post::comments\', $__colCacheKey1);',
            $deleteGraphBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $deleteGraphBlock);
    }

    public function testDynamicTargetUpdateFieldsUsesLookupWhenOwnerKeyMayMutate(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-dynamic-fields.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleDynamicFieldsCache/ExampleDynamicFieldsCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updateComment');
        $this->assertStringContainsString(
            '$__colCacheTargetArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($comment, \'postId\');',
            $updateBlock
        );
        $this->assertStringContainsString(
            '$__targetLookupRows1 = $this->dataAccess->findCommentById($__targetLookupArg1_0);',
            $updateBlock
        );
        $this->assertStringContainsString(
            '$__colCacheTargetLookupOldArg1_0 = is_array($__targetLookupRow1) && array_key_exists(\'post_id\', $__targetLookupRow1) ? $__targetLookupRow1[\'post_id\'] : (null);',
            $updateBlock
        );
        $this->assertStringNotContainsString('$__targetSnapshot1', $updateBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);
    }

    public function testDynamicTargetUpdateFieldsWithoutOldKeySourceGeneratesRuntimeGuard(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-dynamic-fields-guarded.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleDynamicFieldsGuardedCache/ExampleDynamicFieldsGuardedCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updateComment');
        $this->assertStringNotContainsString('$__targetSnapshot1', $updateBlock);
        $this->assertStringContainsString(
            "array_key_exists('postId', \$fields) || array_key_exists('post_id', \$fields)",
            $updateBlock
        );
        $this->assertStringContainsString(
            'requires deterministic old-key source when dynamic fields mutate collection key.',
            $updateBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);
    }

    public function testWriteGraphTargetUpdateFieldsUsesLookupWhenOwnerKeyMayMutate(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-graph-fields.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleGraphFieldsCache/ExampleGraphFieldsCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateFieldsBlock = $this->extractMethodBlock($mapperCode, 'updateCommentFields');
        $this->assertStringContainsString(
            '$__colCacheTargetArg1_0 = ($entity->postId ?? null);',
            $updateFieldsBlock
        );
        $this->assertStringContainsString(
            '$__targetLookupRows1 = $this->dataAccess->findCommentById($__targetLookupArg1_0);',
            $updateFieldsBlock
        );
        $this->assertStringContainsString(
            '$__colCacheTargetLookupOldArg1_0 = is_array($__targetLookupRow1) && array_key_exists(\'post_id\', $__targetLookupRow1) ? $__targetLookupRow1[\'post_id\'] : (null);',
            $updateFieldsBlock
        );
        $this->assertStringContainsString('if ($__colCacheTargetOldArg1_0 === null) {', $updateFieldsBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateFieldsBlock);
    }

    public function testOwnerDynamicUpdateFieldsUsesLookupWhenCollectionKeyMayMutate(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-owner-dynamic-lookup.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleOwnerDynamicLookupCache/ExampleOwnerDynamicLookupCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updatePost');
        $this->assertStringContainsString(
            '$__targetLookupRows1 = $this->dataAccess->findPostById($__targetLookupArg1_0);',
            $updateBlock
        );
        $this->assertStringContainsString(
            '$__colCacheOwnerLookupOldArg1_0 = is_array($__targetLookupRow1) && array_key_exists(\'post_slug\', $__targetLookupRow1) ? $__targetLookupRow1[\'post_slug\'] : (null);',
            $updateBlock
        );
        $this->assertStringContainsString('if ($__colCacheOwnerOldArg1_0 === null) {', $updateBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $updateFieldsBlock = $this->extractMethodBlock($mapperCode, 'updatePostFields');
        $this->assertStringContainsString(
            '$__targetLookupRows1 = $this->dataAccess->findPostById($__targetLookupArg1_0);',
            $updateFieldsBlock
        );
        $this->assertStringContainsString(
            '$__colCacheTargetLookupOldArg1_0 = is_array($__targetLookupRow1) && array_key_exists(\'post_slug\', $__targetLookupRow1) ? $__targetLookupRow1[\'post_slug\'] : (null);',
            $updateFieldsBlock
        );
        $this->assertStringContainsString('if ($__colCacheOldArg1_0 === null) {', $updateFieldsBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateFieldsBlock);
    }

    public function testOwnerDynamicUpdateFieldsWithoutOldKeySourceGeneratesRuntimeGuard(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-owner-dynamic-guarded.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleOwnerDynamicGuardedCache/ExampleOwnerDynamicGuardedCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updatePost');
        $this->assertStringContainsString(
            "is_array(\$__targetSnapshot1) && (array_key_exists('post_slug', \$__targetSnapshot1)",
            $updateBlock
        );
        $this->assertStringContainsString(
            "array_key_exists('postSlug', \$fields) || array_key_exists('post_slug', \$fields) || array_key_exists('slug', \$fields)",
            $updateBlock
        );
        $this->assertStringContainsString(
            'requires deterministic old-key source when dynamic fields mutate collection key.',
            $updateBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);
    }

    public function testOwnerDynamicUpdateUsesWhereOldKeyWhenLookupIsUnavailable(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-owner-dynamic-where.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleOwnerDynamicWhereCache/ExampleOwnerDynamicWhereCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updatePost');
        $this->assertStringContainsString(
            '$__colCacheOwnerWhereArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($post, \'oldSlug\');',
            $updateBlock
        );
        $this->assertStringNotContainsString('findPostById(', $updateBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $updateFieldsBlock = $this->extractMethodBlock($mapperCode, 'updatePostFields');
        $this->assertStringContainsString(
            '$__colCacheOwnerWhereArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($entity, \'oldSlug\');',
            $updateFieldsBlock
        );
        $this->assertStringNotContainsString('findPostById(', $updateFieldsBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateFieldsBlock);
    }

    public function testOwnerCurrentKeyCanComeFromWriteMapWhenResultMapOmitsRelationProperty(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-owner-write-map.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleOwnerWriteMapCache/ExampleOwnerWriteMapCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updatePost');
        $this->assertStringContainsString(
            '$__colCacheOwnerArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($post, \'slug\');',
            $updateBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $updateSelfBlock = $this->extractMethodBlock($mapperCode, 'updatePostSelf');
        $this->assertStringContainsString(
            '$__colCacheArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($entity, \'slug\');',
            $updateSelfBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateSelfBlock);
    }

    public function testWriteGraphTargetUpdateFieldsWithoutOldKeySourceGeneratesRuntimeGuard(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-graph-fields-guarded.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleGraphFieldsGuardedCache/ExampleGraphFieldsGuardedCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateFieldsBlock = $this->extractMethodBlock($mapperCode, 'updateCommentFields');
        $this->assertStringContainsString(
            "is_array(\$__collectionSnapshot) && (array_key_exists('post_id', \$__collectionSnapshot)",
            $updateFieldsBlock
        );
        $this->assertStringContainsString(
            "array_key_exists('postId', \$fields) || array_key_exists('post_id', \$fields)",
            $updateFieldsBlock
        );
        $this->assertStringContainsString(
            'requires deterministic old-key source when dynamic fields mutate collection key.',
            $updateFieldsBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateFieldsBlock);
    }

    public function testDynamicTargetUpdateUsesLookupFallbackWhenSnapshotAndWhereOldKeyAreUnavailable(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-dynamic-lookup.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleDynamicLookupCache/ExampleDynamicLookupCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updateComment');
        $this->assertStringContainsString('$__targetLookupRow1 = null;', $updateBlock);
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findCommentById($__targetLookupArg1_0);', $updateBlock);
        $this->assertStringContainsString('$__colCacheTargetLookupOldArg1_0 = is_array($__targetLookupRow1) && array_key_exists(\'post_id\', $__targetLookupRow1) ? $__targetLookupRow1[\'post_id\'] : (null);', $updateBlock);
        $this->assertStringNotContainsString('$__targetSnapshot1', $updateBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $deleteBlock = $this->extractMethodBlock($mapperCode, 'deleteComment');
        $this->assertStringContainsString('$__targetLookupRow1 = null;', $deleteBlock);
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findCommentById($__targetLookupArg1_0);', $deleteBlock);
        $this->assertStringContainsString('$__colCacheTargetLookupOldArg1_0 = is_array($__targetLookupRow1) && array_key_exists(\'post_id\', $__targetLookupRow1) ? $__targetLookupRow1[\'post_id\'] : (null);', $deleteBlock);
        $this->assertStringNotContainsString('$__targetSnapshot1', $deleteBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $deleteBlock);

        $updateSelfBlock = $this->extractMethodBlock($mapperCode, 'updateCommentSelf');
        $this->assertStringContainsString('$__targetLookupRow1 = null;', $updateSelfBlock);
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findCommentById($__targetLookupArg1_0);', $updateSelfBlock);
        $this->assertStringContainsString('$__colCacheTargetLookupOldArg1_0 = is_array($__targetLookupRow1) && array_key_exists(\'post_id\', $__targetLookupRow1) ? $__targetLookupRow1[\'post_id\'] : (null);', $updateSelfBlock);
        $this->assertStringNotContainsString('$__collectionSnapshot', $updateSelfBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateSelfBlock);

        $deleteGraphBlock = $this->extractMethodBlock($mapperCode, 'deleteCommentGraph');
        $this->assertStringContainsString('$__targetLookupRow1 = null;', $deleteGraphBlock);
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findCommentById($__targetLookupArg1_0);', $deleteGraphBlock);
        $this->assertStringContainsString('$__colCacheTargetLookupOldArg1_0 = is_array($__targetLookupRow1) && array_key_exists(\'post_id\', $__targetLookupRow1) ? $__targetLookupRow1[\'post_id\'] : (null);', $deleteGraphBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $deleteGraphBlock);
    }

    public function testDynamicLookupReadsOldKeyFromPhysicalLookupColumnAcrossAliasMismatch(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-dynamic-lookup-alias.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleDynamicLookupAliasCache/ExampleDynamicLookupAliasCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updateComment');
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findCommentById($__targetLookupArg1_0);', $updateBlock);
        $this->assertStringContainsString(
            '$__colCacheTargetLookupOldArg1_0 = is_array($__targetLookupRow1) && array_key_exists(\'post_owner_ref\', $__targetLookupRow1) ? $__targetLookupRow1[\'post_owner_ref\'] : (is_array($__targetLookupRow1) && array_key_exists(\'post_id\', $__targetLookupRow1) ? $__targetLookupRow1[\'post_id\'] : (null));',
            $updateBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $updateSelfBlock = $this->extractMethodBlock($mapperCode, 'updateCommentSelf');
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findCommentById($__targetLookupArg1_0);', $updateSelfBlock);
        $this->assertStringContainsString(
            '$__colCacheTargetLookupOldArg1_0 = is_array($__targetLookupRow1) && array_key_exists(\'post_owner_ref\', $__targetLookupRow1) ? $__targetLookupRow1[\'post_owner_ref\'] : (is_array($__targetLookupRow1) && array_key_exists(\'post_id\', $__targetLookupRow1) ? $__targetLookupRow1[\'post_id\'] : (null));',
            $updateSelfBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateSelfBlock);
    }

    public function testDirectTargetReparentUsesWhereParamAsOldCollectionKeyWithoutSnapshot(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-reparent-param.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleReparentParamCache/ExampleReparentParamCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updateComment');
        $this->assertStringContainsString('$__targetSnapshot1 = $__targetKey1 !== null ? $this->snapshotStore->get(\'Archetype\\\\Codegen\\\\Post\\\\ExampleReparentParamCache\\\\Comment\', $__targetKey1) : null;', $updateBlock);
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($comment, \'postId\');', $updateBlock);
        $this->assertStringContainsString('$__colCacheTargetWhereArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($comment, \'oldPostId\');', $updateBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleReparentParamCache\\\\Post::comments\', $__colCacheOldKey1);',
            $updateBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $updateSelfBlock = $this->extractMethodBlock($mapperCode, 'updateCommentSelf');
        $this->assertStringContainsString('$__collectionSnapshot = $this->snapshotStore->get(\'Archetype\\\\Codegen\\\\Post\\\\ExampleReparentParamCache\\\\Comment\', $__key);', $updateSelfBlock);
        $this->assertStringContainsString('$__colCacheTargetWhereArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($entity, \'oldPostId\');', $updateSelfBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleReparentParamCache\\\\Post::comments\', $__colCacheOldKey1);',
            $updateSelfBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateSelfBlock);
    }

    public function testEmbeddableTargetOwnerKeyUsesSnapshotColumnKeys(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-embeddable-key.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleEmbeddableKeyCache/ExampleEmbeddableKeyCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updateComment');
        $this->assertStringContainsString('$__targetSnapshot1 = $__targetKey1 !== null ? $this->snapshotStore->get(\'Archetype\\\\Codegen\\\\Post\\\\ExampleEmbeddableKeyCache\\\\Comment\', $__targetKey1) : null;', $updateBlock);
        $this->assertStringContainsString("MapperHelper::readKey(\$comment, 'ownerKey')", $updateBlock);
        $this->assertStringContainsString("array_key_exists('tenant_id', \$__targetSnapshot1)", $updateBlock);
        $this->assertStringContainsString("array_key_exists('post_id', \$__targetSnapshot1)", $updateBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleEmbeddableKeyCache\\\\Post::comments\', $__colCacheOldKey1);',
            $updateBlock
        );

        $updateSelfBlock = $this->extractMethodBlock($mapperCode, 'updateCommentSelf');
        $this->assertStringContainsString('$__collectionSnapshot = $this->snapshotStore->get(\'Archetype\\\\Codegen\\\\Post\\\\ExampleEmbeddableKeyCache\\\\Comment\', $__key);', $updateSelfBlock);
        $this->assertStringContainsString("MapperHelper::readKey(\$entity, 'ownerKey')", $updateSelfBlock);
        $this->assertStringContainsString("array_key_exists('tenant_id', \$__collectionSnapshot)", $updateSelfBlock);
        $this->assertStringContainsString("array_key_exists('post_id', \$__collectionSnapshot)", $updateSelfBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleEmbeddableKeyCache\\\\Post::comments\', $__colCacheOldKey1);',
            $updateSelfBlock
        );
    }

    public function testWriteMapWhereOldKeyIsRecoveredFromObjectBackedWriteMap(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-reparent-write-map-where.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleReparentWriteMapWhereCache/ExampleReparentWriteMapWhereCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updateComment');
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($comment, \'postId\');', $updateBlock);
        $this->assertStringContainsString('$__colCacheTargetWhereArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($comment, \'oldPostId\');', $updateBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleReparentWriteMapWhereCache\\\\Post::comments\', $__colCacheOldKey1);',
            $updateBlock
        );

        $updateSelfBlock = $this->extractMethodBlock($mapperCode, 'updateCommentSelf');
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($entity, \'postId\');', $updateSelfBlock);
        $this->assertStringContainsString('$__colCacheTargetWhereArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($entity, \'oldPostId\');', $updateSelfBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleReparentWriteMapWhereCache\\\\Post::comments\', $__colCacheOldKey1);',
            $updateSelfBlock
        );
    }

    public function testWriteMapWhereOldKeyIsRecoveredAcrossAliasToPhysicalColumnMismatch(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-write-map-alias-where.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleWriteMapAliasWhereCache/ExampleWriteMapAliasWhereCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updateComment');
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = ($comment->postId ?? null);', $updateBlock);
        $this->assertStringContainsString('$__colCacheTargetWhereArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($comment, \'oldPostId\');', $updateBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleWriteMapAliasWhereCache\\\\Post::comments\', $__colCacheOldKey1);',
            $updateBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $updateSelfBlock = $this->extractMethodBlock($mapperCode, 'updateCommentSelf');
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = ($entity->postId ?? null);', $updateSelfBlock);
        $this->assertStringContainsString('$__colCacheTargetWhereArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($entity, \'oldPostId\');', $updateSelfBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleWriteMapAliasWhereCache\\\\Post::comments\', $__colCacheOldKey1);',
            $updateSelfBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateSelfBlock);
    }

    public function testStaticWriteMapPhysicalKeyMutationAcrossAliasMismatchFailsDuringCompilation(): void
    {
        $compiler = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-write-map-physical-mutation.xml');

        $this->assertFileExists($path);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Cached collection relation 'Archetype\\Codegen\\Post\\ExampleWriteMapPhysicalMutationCache\\Post::comments' requires deterministic collection-key invalidation for target update without deterministic old-key source."
        );
        $compiler->compileFile($path);
    }

    public function testUnrecoverableTargetReparentWithoutOldKeySourceFailsDuringCompilation(): void
    {
        $compiler = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-unrecoverable-reparent.xml');

        $this->assertFileExists($path);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Cached collection relation 'Archetype\\Codegen\\Post\\ExampleUnrecoverableReparentCache\\Post::comments' requires deterministic collection-key invalidation for target update without deterministic old-key source."
        );
        $compiler->compileFile($path);
    }

    public function testWriteMapObjectWhereOldKeyUsesCanonicalPropertyForSnakeCaseObjectTokens(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-write-map-object-where.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleWriteMapObjectWhereCache/ExampleWriteMapObjectWhereCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updateComment');
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = ($comment->postId ?? null);', $updateBlock);
        $this->assertStringContainsString('$__colCacheTargetWhereArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($comment, \'oldPostId\');', $updateBlock);
        $this->assertStringNotContainsString("MapperHelper::readKey(\$comment, 'old_post_id')", $updateBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleWriteMapObjectWhereCache\\\\Post::comments\', $__colCacheOldKey1);',
            $updateBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $updateSelfBlock = $this->extractMethodBlock($mapperCode, 'updateCommentSelf');
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = ($entity->postId ?? null);', $updateSelfBlock);
        $this->assertStringContainsString('$__colCacheTargetWhereArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($entity, \'oldPostId\');', $updateSelfBlock);
        $this->assertStringNotContainsString("MapperHelper::readKey(\$entity, 'old_post_id')", $updateSelfBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleWriteMapObjectWhereCache\\\\Post::comments\', $__colCacheOldKey1);',
            $updateSelfBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateSelfBlock);
    }

    public function testTargetCurrentKeyCanComeFromWriteMapWhenResultMapOmitsRelationProperty(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-target-write-map.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleTargetWriteMapCache/ExampleTargetWriteMapCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updateComment');
        $this->assertStringContainsString(
            '$__colCacheTargetArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($comment, \'postId\');',
            $updateBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $updateSelfBlock = $this->extractMethodBlock($mapperCode, 'updateCommentSelf');
        $this->assertStringContainsString(
            '$__colCacheTargetArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($entity, \'postId\');',
            $updateSelfBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateSelfBlock);
    }

    public function testDirectLinkStatementsEvictCollectionKeyForOwner(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-relation-link-collection-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleLinkCache/ExampleLinkCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $linkBlock = $this->extractMethodBlock($mapperCode, 'linkUserProject');
        $this->assertStringContainsString('$__cacheTx = $this->dataAccess->transactionExecutor(\'default\');', $linkBlock);
        $this->assertStringContainsString("\\Archetype\\Codegen\\Runtime\\MapperHelper::readKey(\$user, 'id')", $linkBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleLinkCache\\\\User::projects\', $__colCacheKey1);',
            $linkBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $linkBlock);

        $unlinkByOwnerBlock = $this->extractMethodBlock($mapperCode, 'unlinkUserProjects');
        $this->assertStringContainsString("\\Archetype\\Codegen\\Runtime\\MapperHelper::readKey(\$user, 'id')", $unlinkByOwnerBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleLinkCache\\\\User::projects\', $__colCacheKey1);',
            $unlinkByOwnerBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $unlinkByOwnerBlock);
    }

    public function testDirectOrphanRemovalByOwnerEvictsCollectionKeyFromOwnerScalar(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-relation-orphan-removal-by-owner-collection-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleOrphanRemovalByOwnerCache/ExampleOrphanRemovalByOwnerCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $deleteByOwnerBlock = $this->extractMethodBlock($mapperCode, 'deleteProjectsByUserId');
        $this->assertStringContainsString('$__cacheTx = $this->dataAccess->transactionExecutor(\'default\');', $deleteByOwnerBlock);
        $this->assertStringContainsString('$__colCacheArg1_0 = $id;', $deleteByOwnerBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleOrphanRemovalByOwnerCache\\\\User::projects\', $__colCacheKey1);',
            $deleteByOwnerBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $deleteByOwnerBlock);
    }

    public function testDirectDetachStatementsEvictCollectionKeyForOwner(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-relation-detach-collection-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleDetachCache/ExampleDetachCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $detachByOwnerBlock = $this->extractMethodBlock($mapperCode, 'detachUserProjects');
        $this->assertStringContainsString('$__cacheTx = $this->dataAccess->transactionExecutor(\'default\');', $detachByOwnerBlock);
        $this->assertStringContainsString("\\Archetype\\Codegen\\Runtime\\MapperHelper::readKey(\$user, 'id')", $detachByOwnerBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleDetachCache\\\\User::projects\', $__colCacheKey1);',
            $detachByOwnerBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $detachByOwnerBlock);

        $detachChildBlock = $this->extractMethodBlock($mapperCode, 'detachUserProject');
        $this->assertStringContainsString("\\Archetype\\Codegen\\Runtime\\MapperHelper::readKey(\$user, 'id')", $detachChildBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleDetachCache\\\\User::projectsByProject\', $__colCacheKey1);',
            $detachChildBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $detachChildBlock);
    }

    public function testDirectDetachStatementUsesTargetLookupWhenOnlyChildIdIsAvailable(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-relation-detach-collection-cache-lookup.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleDetachLookupCache/ExampleDetachLookupCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $detachBlock = $this->extractMethodBlock($mapperCode, 'detachProjectByLookup');
        $this->assertStringContainsString('$__targetLookupRow1 = null;', $detachBlock);
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findProjectById($__targetLookupArg1_0);', $detachBlock);
        $this->assertStringContainsString('$__colCacheTargetLookupOldArg1_0 = is_array($__targetLookupRow1) && array_key_exists(\'user_id\', $__targetLookupRow1) ? $__targetLookupRow1[\'user_id\'] : (null);', $detachBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleDetachLookupCache\\\\User::projects\', $__colCacheKey1);',
            $detachBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $detachBlock);
    }

    public function testDirectDetachBatchStatementUsesTargetLookupPerItem(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-relation-detach-collection-cache-lookup.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleDetachLookupCache/ExampleDetachLookupCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $detachBatchBlock = $this->extractMethodBlock($mapperCode, 'detachProjectsBatch');
        $this->assertStringContainsString('$__colCacheBatchItems1 = [];', $detachBatchBlock);
        $this->assertStringNotContainsString('$items =', $detachBatchBlock);
        $this->assertStringContainsString('foreach ($__colCacheBatchItems1 as $__colCacheBatchItem1) {', $detachBatchBlock);
        $this->assertStringContainsString('$this->dataAccess->detachProjectsBatch($__colCacheBatchItems1)', $detachBatchBlock);
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findProjectById($__targetLookupArg1_0);', $detachBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchTargetLookupArg1_0 = is_array($__targetLookupRow1) && array_key_exists(\'user_id\', $__targetLookupRow1) ? $__targetLookupRow1[\'user_id\'] : (null);', $detachBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchKeys1 = [];', $detachBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchResolvedKey1 = $this->l2CollectionCacheKey(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleDetachLookupCache\\\\User::projects\', $__colCacheParams1);', $detachBatchBlock);
        $this->assertStringContainsString('foreach (array_keys($__colCacheBatchKeys1) as $__colCacheBatchResolvedKey1) {', $detachBatchBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleDetachLookupCache\\\\User::projects\', $__colCacheBatchResolvedKey1);',
            $detachBatchBlock
        );
    }

    public function testDirectDeleteBatchStatementUsesTargetLookupPerItem(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-relation-delete-batch-collection-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleDeleteBatchCache/ExampleDeleteBatchCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $deleteBatchBlock = $this->extractMethodBlock($mapperCode, 'deleteProjectsBatch');
        $this->assertStringContainsString('$__colCacheBatchItems1 = [];', $deleteBatchBlock);
        $this->assertStringNotContainsString('$items =', $deleteBatchBlock);
        $this->assertStringContainsString('foreach ($__colCacheBatchItems1 as $__colCacheBatchItem1) {', $deleteBatchBlock);
        $this->assertStringContainsString('$this->dataAccess->deleteProjectsBatch($__colCacheBatchItems1)', $deleteBatchBlock);
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findProjectById($__targetLookupArg1_0);', $deleteBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchTargetLookupArg1_0 = is_array($__targetLookupRow1) && array_key_exists(\'user_id\', $__targetLookupRow1) ? $__targetLookupRow1[\'user_id\'] : (null);', $deleteBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchKeys1 = [];', $deleteBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchResolvedKey1 = $this->l2CollectionCacheKey(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleDeleteBatchCache\\\\User::projects\', $__colCacheParams1);', $deleteBatchBlock);
        $this->assertStringContainsString('foreach (array_keys($__colCacheBatchKeys1) as $__colCacheBatchResolvedKey1) {', $deleteBatchBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleDeleteBatchCache\\\\User::projects\', $__colCacheBatchResolvedKey1);',
            $deleteBatchBlock
        );
    }

    public function testDirectUpdateBatchStatementUsesDualKeyInvalidationForReparent(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-relation-update-batch-collection-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleUpdateBatchCache/ExampleUpdateBatchCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateBatchBlock = $this->extractMethodBlock($mapperCode, 'updateProjectsBatch');
        $this->assertStringContainsString('$__colCacheBatchItems1 = [];', $updateBatchBlock);
        $this->assertStringNotContainsString('$items =', $updateBatchBlock);
        $this->assertStringContainsString('foreach ($__colCacheBatchItems1 as $__colCacheBatchItem1) {', $updateBatchBlock);
        $this->assertStringContainsString('$this->dataAccess->updateProjectsBatch($__colCacheBatchItems1)', $updateBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchTargetArg1_0 = is_object($__colCacheBatchItem1) ? (\\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($__colCacheBatchItem1, \'userId\')) : null;', $updateBatchBlock);
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findProjectById($__targetLookupArg1_0);', $updateBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchTargetLookupArg1_0 = is_array($__targetLookupRow1) && array_key_exists(\'user_id\', $__targetLookupRow1) ? $__targetLookupRow1[\'user_id\'] : (null);', $updateBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchKeys1 = [];', $updateBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchOldKeys1 = [];', $updateBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchResolvedKey1 = $this->l2CollectionCacheKey(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleUpdateBatchCache\\\\User::projects\', $__colCacheParams1);', $updateBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchResolvedOldKey1 = $this->l2CollectionCacheKey(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleUpdateBatchCache\\\\User::projects\', $__colCacheOldParams1);', $updateBatchBlock);
        $this->assertStringContainsString('foreach (array_keys($__colCacheBatchOldKeys1) as $__colCacheBatchResolvedOldKey1) {', $updateBatchBlock);
        $this->assertStringContainsString('if (!isset($__colCacheBatchKeys1[$__colCacheBatchResolvedOldKey1])) {', $updateBatchBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleUpdateBatchCache\\\\User::projects\', $__colCacheBatchResolvedOldKey1);',
            $updateBatchBlock
        );
    }

    public function testDirectInsertBatchStatementUsesCurrentItemOwnerKey(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-relation-insert-batch-collection-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleInsertBatchCache/ExampleInsertBatchCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $insertBatchBlock = $this->extractMethodBlock($mapperCode, 'insertProjectsBatch');
        $this->assertStringContainsString('$__colCacheBatchItems1 = [];', $insertBatchBlock);
        $this->assertStringNotContainsString('$items =', $insertBatchBlock);
        $this->assertStringContainsString('foreach ($__colCacheBatchItems1 as $__colCacheBatchItem1) {', $insertBatchBlock);
        $this->assertStringContainsString('$this->dataAccess->insertProjectsBatch($__colCacheBatchItems1)', $insertBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchTargetArg1_0 = is_object($__colCacheBatchItem1) ? (\\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($__colCacheBatchItem1, \'userId\')) : null;', $insertBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchKeys1 = [];', $insertBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchResolvedKey1 = $this->l2CollectionCacheKey(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleInsertBatchCache\\\\User::projects\', $__colCacheParams1);', $insertBatchBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleInsertBatchCache\\\\User::projects\', $__colCacheBatchResolvedKey1);',
            $insertBatchBlock
        );
    }

    public function testIdsOnlyCollectionEntryGeneratesTargetLookupRecoveryPlan(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-target-entity.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleTargetEntityCollectionCache/ExampleTargetEntityCollectionCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $this->assertStringContainsString('private function l2CollectionCacheReadEntryIds(string $relationId, string $key, mixed $entry): ?array', $mapperCode);
        $this->assertStringContainsString('private function l2CollectionCacheHydrateRows(string $relationId, array $ids): ?array', $mapperCode);
        $this->assertStringContainsString('private function l2CollectionCacheLoadTargetRow(string $relationId, array $id): ?array', $mapperCode);
        $this->assertStringContainsString("'targetType' => 'Archetype\\\\Codegen\\\\Post\\\\ExampleTargetEntityCollectionCache\\\\Comment'", $mapperCode);
        self::assertStringContainsString("\$this->dataAccess->getCommentById(\$id['id'])", $mapperCode);
        self::assertStringNotContainsString("'targetLookup' =>", $mapperCode);
        self::assertStringNotContainsString('$this->dataAccess->{$statementId}', $mapperCode);

        $findPostsBlock = $this->extractMethodBlock($mapperCode, 'findPostsByUser');
        $this->assertStringContainsString('$this->l2CollectionCacheLoadRows(', $findPostsBlock);
        $this->assertStringContainsString('$this->l2CollectionCacheStoreRows(', $findPostsBlock);
    }

    public function testBatchCollectionReadThroughGeneratesPerOwnerCacheSplit(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-batch.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleBatchCollectionCache/ExampleBatchCollectionCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $findPostsBlock = $this->extractMethodBlock($mapperCode, 'findPostsByUser');
        $this->assertStringContainsString('unset($__relKeys1[$__owner]);', $findPostsBlock);
        $this->assertStringContainsString('$this->l2CollectionCacheLoadRows(\'Archetype\\\\Codegen\\\\Post\\\\ExampleBatchCollectionCache\\\\Post::comments\'', $findPostsBlock);
        $this->assertStringContainsString('$this->dataAccess->findCommentsByPosts($__chunk)', $findPostsBlock);
        $this->assertStringContainsString('$this->l2CollectionCacheStoreRows(\'Archetype\\\\Codegen\\\\Post\\\\ExampleBatchCollectionCache\\\\Post::comments\'', $findPostsBlock);
        $this->assertStringContainsString('$__row[\'post_id\']', $findPostsBlock);
        $this->assertStringContainsString('$__storeRows[$__owner][] = $__row;', $findPostsBlock);
    }

    private function extractMethodBlock(string $code, string $method): string
    {
        $needle = "public function {$method}(";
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
