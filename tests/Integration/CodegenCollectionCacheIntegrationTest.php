<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenCollectionCacheIntegrationTest extends TestCase
{
    public function testReadOnlySelectCollectionGeneratesL2ReadThrough(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache.xml');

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
        $mapper = new GeneratedClassSource($mapperCode, $mapping->symbols->mapper);
        $registry = new GeneratedClassSource($files[$registryPath], $mapping->symbols->registry);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);

        self::assertStringContainsString('private readonly ?\\Archetype\\Cache\\L2CacheFactory $l2CacheFactory = null', $mapper->publicMethod('__construct'));
        self::assertStringStartsWith('private function l2CollectionCachePersister(string $relationId)', $mapper->privateMethod('l2CollectionCachePersister'));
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
        self::assertStringStartsWith('private function l2CollectionCacheEvict(string $relationId, ?string $key): void', $mapper->privateMethod('l2CollectionCacheEvict'));
        self::assertStringStartsWith(
            'public function transactionExecutor(string $client): \\Archetype\\Database\\TransactionExecutor',
            $dataAccess->publicMethod('transactionExecutor')
        );

        $findPostsBlock = $mapper->publicMethod('findPostsByUser');
        $this->assertStringContainsString(
            '$this->l2CollectionCacheKey(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments\'',
            $findPostsBlock
        );
        $this->assertStringContainsString('$this->l2CollectionCacheLoadRows(', $findPostsBlock);
        $this->assertStringContainsString('$this->dataAccess->findCommentsByPost(', $findPostsBlock);
        $this->assertStringContainsString('$this->l2CollectionCacheStoreRows(', $findPostsBlock);
        $this->assertStringContainsString('foreach ($__relData as $__itemRow)', $findPostsBlock);
        $this->assertStringContainsString('$this->hydrateFindCommentsByPostResult($__itemRow, $__relTx)', $findPostsBlock);
        $this->assertStringContainsString("'postId' =>", $findPostsBlock);
        $this->assertStringNotContainsString("'post_id' =>", $findPostsBlock);

        $comments = $mapper->publicMethod('findCommentsByPost');
        self::assertStringContainsString('$this->dataAccess->findCommentsByPost($postId)', $comments);
        self::assertStringContainsString('$this->hydrateFindCommentsByPostResult($__itemRow, $__relTx)', $comments);
        $hydrate = $mapper->privateMethod('hydrateFindCommentsByPostResult');
        self::assertStringContainsString('$this->objectConstructor->buildForComment($row)', $hydrate);

        $updatePostBlock = $mapper->publicMethod('updatePostSelf');
        $this->assertStringContainsString('$__tx = $this->dataAccess->transactionExecutor(\'default\');', $updatePostBlock);
        $this->assertStringContainsString('$__cacheTx = \\Archetype\\Database\\TransactionScope::activeHooks($__tx);', $updatePostBlock);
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

        $directUpdatePostBlock = $mapper->publicMethod('updatePost');
        $this->assertStringContainsString('$__targetSnapshot1 = $__targetKey1 !== null ? $this->snapshotStore->get(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post\', $__targetKey1) : null;', $directUpdatePostBlock);
        $this->assertStringContainsString('$__colCacheOwnerArg1_0 = ($post->id ?? null);', $directUpdatePostBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments\', $__colCacheKey1);',
            $directUpdatePostBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $directUpdatePostBlock);

        $updateCommentBlock = $mapper->publicMethod('updateCommentSelf');
        $this->assertStringContainsString('$__tx = $this->dataAccess->transactionExecutor(\'default\');', $updateCommentBlock);
        $this->assertStringContainsString('$__cacheTx = \\Archetype\\Database\\TransactionScope::activeHooks($__tx);', $updateCommentBlock);
        $this->assertStringContainsString('$__collectionSnapshot = $this->snapshotStore->get(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Comment\', $__key);', $updateCommentBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments\', $__colCacheKey1);',
            $updateCommentBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictTargetRegions(', $updateCommentBlock);

        $directUpdateCommentBlock = $mapper->publicMethod('updateComment');
        $this->assertSame(1, substr_count($directUpdateCommentBlock, '$this->snapshotStore->get('));
        $this->assertStringContainsString('$__original = $this->snapshotStore->get(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Comment\', $__key);', $directUpdateCommentBlock);
        $this->assertStringNotContainsString('$__targetKeyPart', $directUpdateCommentBlock);
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = ($comment->postId ?? null);', $directUpdateCommentBlock);
        $this->assertStringContainsString('$__colCacheTargetOldArg1_0 = (is_array($__original) && array_key_exists(\'postId\', $__original) ? $__original[\'postId\'] : (is_array($__original) && array_key_exists(\'post_id\', $__original) ? $__original[\'post_id\'] : null));', $directUpdateCommentBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments\', $__colCacheKey1);',
            $directUpdateCommentBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictTargetRegions(', $directUpdateCommentBlock);

        $deleteCommentBlock = $mapper->publicMethod('deleteCommentGraph');
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments\', $__colCacheKey1);',
            $deleteCommentBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictTargetRegions(', $deleteCommentBlock);

        $directDeleteCommentBlock = $mapper->publicMethod('deleteComment');
        $this->assertStringContainsString('$__targetSnapshot1', $directDeleteCommentBlock);
        $this->assertStringContainsString('$__colCacheTargetLookupOldArg1_0 = ', $directDeleteCommentBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments\', $__colCacheKey1);',
            $directDeleteCommentBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictTargetRegions(', $directDeleteCommentBlock);

        $deletePostBlock = $mapper->publicMethod('deletePostGraph');
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments\', $__colCacheKey1);',
            $deletePostBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictOwnerRegions(', $deletePostBlock);

        $directDeletePostBlock = $mapper->publicMethod('deletePost');
        $this->assertStringContainsString('$__colCacheOwnerArg1_0 = $id;', $directDeletePostBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleNestedCache\\\\Post::comments\', $__colCacheKey1);',
            $directDeletePostBlock
        );

        $this->assertStringContainsString(
            'return new ExampleNestedCacheMapper($dataAccess, $objectConstructor, $context, $l2CacheFactory, $l2CacheLogger);',
            $registry->publicMethod('create')
        );
    }

    public function testLazyReadOnlySelectCollectionUsesL2ReadThrough(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-lazy.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleLazyCollectionCache/ExampleLazyCollectionCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $lazyBlock = $mapper->publicMethod('loadComments');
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
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-readwrite.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleNestedCache/ExampleNestedCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];
        $mapper = new GeneratedClassSource($mapperCode, $mapping->symbols->mapper);

        $this->assertStringContainsString("'usage' => 'read_write'", $mapperCode);
        $this->assertStringContainsString("'region' => 'posts.comments.rw'", $mapperCode);

        $findPostsBlock = $mapper->publicMethod('findPostsByUser');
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
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-target-select.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleTargetSelectCollectionCache/ExampleTargetSelectCollectionCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $findPostsBlock = $mapper->publicMethod('findPostsByUser');
        $this->assertStringContainsString('$this->l2CollectionCacheLoadRows(', $findPostsBlock);
        $this->assertStringContainsString('$this->l2CollectionCacheStoreRows(', $findPostsBlock);
        $this->assertStringContainsString('$this->hydrateFindCommentsByPostResult($__relData)', $findPostsBlock);
        $this->assertStringNotContainsString('$this->findUserById(', $findPostsBlock);

        $comments = $mapper->publicMethod('findCommentsByPost');
        self::assertStringContainsString('$this->dataAccess->findCommentsByPost($postId)', $comments);
        self::assertStringContainsString('$this->hydrateFindCommentsByPostResult($data)', $comments);
        self::assertStringNotContainsString('$this->findUserById(', $comments);
        $hydrate = $mapper->privateMethod('hydrateFindCommentsByPostResult');
        self::assertStringContainsString('$this->objectConstructor->buildForComment(', $hydrate);
        self::assertStringContainsString('$this->findUserById(', $hydrate);
    }

    public function testDirectTargetCrudUsesWriteMapWhenTargetResultMapHasNoOwnerKey(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-write-map.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleWriteMapCache/ExampleWriteMapCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $insert = $mapper->publicMethod('insertComment');
        self::assertStringContainsString('return $this->executeInsertCommentDml($comment);', $insert);
        self::assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $insert);
        $executeInsert = $mapper->privateMethod('executeInsertCommentDml');
        self::assertStringContainsString(
            '$this->dataAccess->insertComment($comment, $__expectedKeys + [\'comment__postId\' => $__colCacheTargetArg1_0])',
            $executeInsert,
        );

        $updateSelf = $mapper->publicMethod('updateCommentSelf');
        self::assertStringNotContainsString('$__collectionSnapshot', $updateSelf);
        foreach ([
            [$executeInsert, '$comment'],
            [$mapper->publicMethod('updateComment'), '$comment'],
            [$mapper->publicMethod('deleteComment'), '$comment'],
            [$updateSelf, '$entity'],
            [$mapper->publicMethod('deleteCommentGraph'), '$entity'],
        ] as [$body, $argument]) {
            self::assertStringContainsString(
                '$__colCacheTargetArg1_0 = \Archetype\Codegen\Runtime\MapperHelper::readKey(' . $argument . ', \'postId\');',
                $body
            );
            self::assertStringContainsString(
                '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleWriteMapCache\\\\Post::comments\', $__colCacheKey1);',
                $body
            );
            self::assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $body);
        }
    }

    public function testDynamicTargetUpdateFieldsUsesLookupWhenOwnerKeyMayMutate(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-dynamic-fields.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleDynamicFieldsCache/ExampleDynamicFieldsCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $updateBlock = $mapper->publicMethod('updateComment');
        $this->assertStringContainsString(
            '$__colCacheTargetArg1_0 = ($comment->postId ?? null);',
            $updateBlock
        );
        $this->assertStringContainsString(
            '$__targetLookupRows1 = $this->dataAccess->findCommentById($__targetLookupArg1_0);',
            $updateBlock
        );
        $this->assertStringContainsString(
            '$__colCacheTargetLookupOldArg1_0 = $__targetLookupRow1[\'post_id\'] ?? null;',
            $updateBlock
        );
        $this->assertStringNotContainsString('$__targetSnapshot1', $updateBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);
    }

    public function testDynamicTargetUpdateFieldsWithoutOldKeySourceGeneratesRuntimeGuard(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-dynamic-fields-guarded.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleDynamicFieldsGuardedCache/ExampleDynamicFieldsGuardedCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $updateBlock = $mapper->publicMethod('updateComment');
        $this->assertStringNotContainsString('$__targetSnapshot1', $updateBlock);
        $this->assertStringContainsString(
            "array_key_exists('postId', \$fields)",
            $updateBlock
        );
        $this->assertStringNotContainsString("array_key_exists('post_id', \$fields)", $updateBlock);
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
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-graph-fields.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleGraphFieldsCache/ExampleGraphFieldsCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $updateFieldsBlock = $mapper->publicMethod('updateCommentFields');
        $this->assertStringContainsString(
            '$__colCacheTargetArg1_0 = ($entity->postId ?? null);',
            $updateFieldsBlock
        );
        $this->assertStringContainsString(
            '$__targetLookupRows1 = $this->dataAccess->findCommentById($__targetLookupArg1_0);',
            $updateFieldsBlock
        );
        $this->assertStringContainsString(
            '$__colCacheTargetLookupOldArg1_0 = $__targetLookupRow1[\'post_id\'] ?? null;',
            $updateFieldsBlock
        );
        $this->assertStringContainsString('if (!(is_array($__collectionSnapshot) && (array_key_exists(\'post_id\', $__collectionSnapshot)', $updateFieldsBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateFieldsBlock);
    }

    public function testOwnerDynamicUpdateFieldsUsesLookupWhenCollectionKeyMayMutate(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-owner-dynamic-lookup.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleOwnerDynamicLookupCache/ExampleOwnerDynamicLookupCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $updateBlock = $mapper->publicMethod('updatePost');
        $this->assertStringContainsString(
            '$__targetLookupRows1 = $this->dataAccess->findPostById($__targetLookupArg1_0);',
            $updateBlock
        );
        $this->assertStringContainsString(
            '$__colCacheOwnerLookupOldArg1_0 = $__targetLookupRow1[\'post_slug\'] ?? null;',
            $updateBlock
        );
        $this->assertStringContainsString('if (!(is_array($__targetSnapshot1) && (array_key_exists(\'post_slug\', $__targetSnapshot1)', $updateBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $updateFieldsBlock = $mapper->publicMethod('updatePostFields');
        $this->assertStringContainsString(
            '$__targetLookupRows1 = $this->dataAccess->findPostById($__targetLookupArg1_0);',
            $updateFieldsBlock
        );
        $this->assertStringContainsString(
            '$__colCacheOwnerLookupOldArg1_0 = $__targetLookupRow1[\'post_slug\'] ?? null;',
            $updateFieldsBlock
        );
        $this->assertStringContainsString('if (!(is_array($__collectionSnapshot) && (array_key_exists(\'post_slug\', $__collectionSnapshot)', $updateFieldsBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateFieldsBlock);
    }

    public function testOwnerDynamicUpdateFieldsWithoutOldKeySourceGeneratesRuntimeGuard(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-owner-dynamic-guarded.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleOwnerDynamicGuardedCache/ExampleOwnerDynamicGuardedCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $updateBlock = $mapper->publicMethod('updatePost');
        $this->assertStringContainsString(
            "is_array(\$__targetSnapshot1) && (array_key_exists('post_slug', \$__targetSnapshot1)",
            $updateBlock
        );
        $this->assertStringContainsString(
            "array_key_exists('slug', \$fields)",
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
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-owner-dynamic-where.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleOwnerDynamicWhereCache/ExampleOwnerDynamicWhereCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $updateBlock = $mapper->publicMethod('updatePost');
        $this->assertStringContainsString(
            '$__colCacheOwnerWhereArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($post, \'oldSlug\');',
            $updateBlock
        );
        $this->assertStringNotContainsString('findPostById(', $updateBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $updateFieldsBlock = $mapper->publicMethod('updatePostFields');
        $this->assertStringContainsString(
            '$__colCacheOwnerWhereArg1_0 = ($entity->oldSlug ?? null);',
            $updateFieldsBlock
        );
        $this->assertStringNotContainsString('findPostById(', $updateFieldsBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateFieldsBlock);
    }

    public function testOwnerCurrentKeyCanComeFromWriteMapWhenResultMapOmitsRelationProperty(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-owner-write-map.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleOwnerWriteMapCache/ExampleOwnerWriteMapCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $updateBlock = $mapper->publicMethod('updatePost');
        $this->assertStringContainsString(
            '$__colCacheOwnerArg1_0 = ($post->slug ?? null);',
            $updateBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $updateSelfBlock = $mapper->publicMethod('updatePostSelf');
        $this->assertStringContainsString(
            '$__colCacheOwnerArg1_0 = ($entity->slug ?? null);',
            $updateSelfBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateSelfBlock);
    }

    public function testWriteGraphTargetUpdateFieldsWithoutOldKeySourceGeneratesRuntimeGuard(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-graph-fields-guarded.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleGraphFieldsGuardedCache/ExampleGraphFieldsGuardedCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $updateFieldsBlock = $mapper->publicMethod('updateCommentFields');
        $this->assertStringContainsString(
            "is_array(\$__collectionSnapshot) && (array_key_exists('post_id', \$__collectionSnapshot)",
            $updateFieldsBlock
        );
        $this->assertStringContainsString(
            "array_key_exists('postId', \$fields)",
            $updateFieldsBlock
        );
        $this->assertStringNotContainsString("array_key_exists('post_id', \$fields)", $updateFieldsBlock);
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
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-dynamic-lookup.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleDynamicLookupCache/ExampleDynamicLookupCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $updateBlock = $mapper->publicMethod('updateComment');
        $this->assertStringContainsString('if (count($__targetLookupRows1) !== 1) {', $updateBlock);
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findCommentById($__targetLookupArg1_0);', $updateBlock);
        $this->assertStringContainsString('$__colCacheTargetLookupOldArg1_0 = $__targetLookupRow1[\'post_id\'] ?? null;', $updateBlock);
        $this->assertStringNotContainsString('$__targetSnapshot1', $updateBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $deleteBlock = $mapper->publicMethod('deleteComment');
        $this->assertStringContainsString('if (count($__targetLookupRows1) !== 1) {', $deleteBlock);
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findCommentById($__targetLookupArg1_0);', $deleteBlock);
        $this->assertStringContainsString('$__colCacheTargetLookupOldArg1_0 = $__targetLookupRow1[\'post_id\'] ?? null;', $deleteBlock);
        $this->assertStringNotContainsString('$__targetSnapshot1', $deleteBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $deleteBlock);

        $updateSelfBlock = $mapper->publicMethod('updateCommentSelf');
        $this->assertStringContainsString('if (count($__targetLookupRows1) !== 1) {', $updateSelfBlock);
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findCommentById($__targetLookupArg1_0);', $updateSelfBlock);
        $this->assertStringContainsString('$__colCacheTargetLookupOldArg1_0 = $__targetLookupRow1[\'post_id\'] ?? null;', $updateSelfBlock);
        $this->assertStringNotContainsString('$__collectionSnapshot', $updateSelfBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateSelfBlock);

        $deleteGraphBlock = $mapper->publicMethod('deleteCommentGraph');
        $this->assertStringContainsString('if (count($__targetLookupRows1) !== 1) {', $deleteGraphBlock);
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findCommentById($__targetLookupArg1_0);', $deleteGraphBlock);
        $this->assertStringContainsString('$__colCacheTargetLookupOldArg1_0 = $__targetLookupRow1[\'post_id\'] ?? null;', $deleteGraphBlock);
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $deleteGraphBlock);
    }

    public function testDynamicLookupUsesOnlyTheMappedOutputAliasOfTheWriteColumn(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-dynamic-lookup-alias.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleDynamicLookupAliasCache/ExampleDynamicLookupAliasCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $updateBlock = $mapper->publicMethod('updateComment');
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findCommentById($__targetLookupArg1_0);', $updateBlock);
        $this->assertStringContainsString(
            '$__colCacheTargetLookupOldArg1_0 = $__targetLookupRow1[\'post_owner_ref\'] ?? null;',
            $updateBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $updateSelfBlock = $mapper->publicMethod('updateCommentSelf');
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findCommentById($__targetLookupArg1_0);', $updateSelfBlock);
        $this->assertStringContainsString(
            '$__colCacheTargetLookupOldArg1_0 = $__targetLookupRow1[\'post_owner_ref\'] ?? null;',
            $updateSelfBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateSelfBlock);
    }

    public function testDirectTargetReparentUsesWhereParamAsOldCollectionKeyWithoutSnapshot(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-reparent-param.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleReparentParamCache/ExampleReparentParamCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $updateBlock = $mapper->publicMethod('updateComment');
        $this->assertStringContainsString('$__targetSnapshot1 = $__targetKey1 !== null ? $this->snapshotStore->get(\'Archetype\\\\Codegen\\\\Post\\\\ExampleReparentParamCache\\\\Comment\', $__targetKey1) : null;', $updateBlock);
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($comment, \'postId\');', $updateBlock);
        $this->assertStringContainsString('$__colCacheTargetWhereArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($comment, \'oldPostId\');', $updateBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleReparentParamCache\\\\Post::comments\', $__colCacheOldKey1);',
            $updateBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $updateSelfBlock = $mapper->publicMethod('updateCommentSelf');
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
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-embeddable-key.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleEmbeddableKeyCache/ExampleEmbeddableKeyCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $updateBlock = $mapper->publicMethod('updateComment');
        $this->assertStringContainsString('$__targetSnapshot1 = $__targetKey1 !== null ? $this->snapshotStore->get(\'Archetype\\\\Codegen\\\\Post\\\\ExampleEmbeddableKeyCache\\\\Comment\', $__targetKey1) : null;', $updateBlock);
        $this->assertStringContainsString("MapperHelper::readKey(\$comment, 'ownerKey')", $updateBlock);
        $this->assertStringContainsString("array_key_exists('tenant_id', \$__targetSnapshot1)", $updateBlock);
        $this->assertStringContainsString("array_key_exists('post_id', \$__targetSnapshot1)", $updateBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleEmbeddableKeyCache\\\\Post::comments\', $__colCacheOldKey1);',
            $updateBlock
        );

        $updateSelfBlock = $mapper->publicMethod('updateCommentSelf');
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
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-reparent-write-map-where.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleReparentWriteMapWhereCache/ExampleReparentWriteMapWhereCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $updateBlock = $mapper->publicMethod('updateComment');
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($comment, \'postId\');', $updateBlock);
        $this->assertStringContainsString('$__colCacheTargetWhereArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($comment, \'oldPostId\');', $updateBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleReparentWriteMapWhereCache\\\\Post::comments\', $__colCacheOldKey1);',
            $updateBlock
        );

        $updateSelfBlock = $mapper->publicMethod('updateCommentSelf');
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
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-write-map-alias-where.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleWriteMapAliasWhereCache/ExampleWriteMapAliasWhereCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $updateBlock = $mapper->publicMethod('updateComment');
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = ($comment->postId ?? null);', $updateBlock);
        $this->assertStringContainsString('$__colCacheTargetWhereArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($comment, \'oldPostId\');', $updateBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleWriteMapAliasWhereCache\\\\Post::comments\', $__colCacheOldKey1);',
            $updateBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $updateSelfBlock = $mapper->publicMethod('updateCommentSelf');
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = ($entity->postId ?? null);', $updateSelfBlock);
        $this->assertStringContainsString('$__colCacheTargetWhereArg1_0 = ($entity->oldPostId ?? null);', $updateSelfBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleWriteMapAliasWhereCache\\\\Post::comments\', $__colCacheOldKey1);',
            $updateSelfBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateSelfBlock);
    }

    public function testStaticWriteMapPhysicalKeyMutationAcrossAliasMismatchFailsDuringCompilation(): void
    {
        $compiler = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-write-map-physical-mutation.xml');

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
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-unrecoverable-reparent.xml');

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
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-write-map-object-where.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleWriteMapObjectWhereCache/ExampleWriteMapObjectWhereCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $updateBlock = $mapper->publicMethod('updateComment');
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = ($comment->postId ?? null);', $updateBlock);
        $this->assertStringContainsString('$__colCacheTargetWhereArg1_0 = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($comment, \'oldPostId\');', $updateBlock);
        $this->assertStringNotContainsString("MapperHelper::readKey(\$comment, 'old_post_id')", $updateBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Post\\\\ExampleWriteMapObjectWhereCache\\\\Post::comments\', $__colCacheOldKey1);',
            $updateBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $updateSelfBlock = $mapper->publicMethod('updateCommentSelf');
        $this->assertStringContainsString('$__colCacheTargetArg1_0 = ($entity->postId ?? null);', $updateSelfBlock);
        $this->assertStringContainsString('$__colCacheTargetWhereArg1_0 = ($entity->oldPostId ?? null);', $updateSelfBlock);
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
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-target-write-map.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleTargetWriteMapCache/ExampleTargetWriteMapCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $updateBlock = $mapper->publicMethod('updateComment');
        $this->assertStringContainsString(
            '$__colCacheTargetArg1_0 = ($comment->postId ?? null);',
            $updateBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateBlock);

        $updateSelfBlock = $mapper->publicMethod('updateCommentSelf');
        $this->assertStringContainsString(
            '$__colCacheTargetArg1_0 = ($entity->postId ?? null);',
            $updateSelfBlock
        );
        $this->assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $updateSelfBlock);
    }

    public function testDirectLinkStatementsEvictCollectionKeyForOwner(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-relation-link-collection-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleLinkCache/ExampleLinkCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        self::assertStringContainsString(
            'return $this->executeLinkUserProjectDml($user, $project);',
            $mapper->publicMethod('linkUserProject')
        );
        self::assertStringContainsString(
            'return $this->executeUnlinkUserProjectsDml($user);',
            $mapper->publicMethod('unlinkUserProjects')
        );

        $link = $mapper->privateMethod('executeLinkUserProjectDml');
        $unlink = $mapper->privateMethod('executeUnlinkUserProjectsDml');
        self::assertStringContainsString('$this->dataAccess->linkUserProject($user, $project)', $link);
        self::assertStringContainsString('$this->dataAccess->unlinkUserProjects($user)', $unlink);
        foreach ([$link, $unlink] as $body) {
            self::assertOwnerEviction(
                $body,
                \Archetype\Codegen\Relations\ExampleLinkCache\User::class . '::projects',
                '\Archetype\Codegen\Runtime\MapperHelper::readKey($user, \'id\')'
            );
        }
    }

    public function testDirectOrphanRemovalByOwnerEvictsCollectionKeyFromOwnerScalar(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-relation-orphan-removal-by-owner-collection-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleOrphanRemovalByOwnerCache/ExampleOrphanRemovalByOwnerCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        self::assertStringContainsString(
            'return $this->executeDeleteProjectsByUserIdDml($id);',
            $mapper->publicMethod('deleteProjectsByUserId')
        );
        $delete = $mapper->privateMethod('executeDeleteProjectsByUserIdDml');
        self::assertStringContainsString('$this->dataAccess->deleteProjectsByUserId($id)', $delete);
        self::assertOwnerEviction(
            $delete,
            \Archetype\Codegen\Relations\ExampleOrphanRemovalByOwnerCache\User::class . '::projects',
            '$id'
        );
    }

    public function testDirectDetachStatementsEvictCollectionKeyForOwner(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-relation-detach-collection-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleDetachCache/ExampleDetachCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $owner = \Archetype\Codegen\Relations\ExampleDetachCache\User::class;
        $id = '\Archetype\Codegen\Runtime\MapperHelper::readKey($user, \'id\')';
        self::assertStringContainsString(
            'return $this->executeDetachUserProjectsDml($user, $user_id);',
            $mapper->publicMethod('detachUserProjects')
        );
        $byOwner = $mapper->privateMethod('executeDetachUserProjectsDml');
        self::assertStringContainsString('$this->dataAccess->detachUserProjects($user, $user_id)', $byOwner);
        self::assertOwnerEviction($byOwner, $owner . '::projects', $id);

        self::assertStringContainsString(
            'return $this->executeDetachUserProjectDml($user, $project);',
            $mapper->publicMethod('detachUserProject')
        );
        $byChild = $mapper->privateMethod('executeDetachUserProjectDml');
        self::assertStringContainsString(
            '$this->dataAccess->detachUserProject($user, $project, [\'user__id\' => $__colCacheArg1_0])',
            $byChild,
        );
        self::assertOwnerEviction($byChild, $owner . '::projectsByProject', $id);
    }

    private static function assertOwnerEviction(string $body, string $relation, string $ownerKey): void
    {
        self::assertStringContainsString('$__tx = $this->dataAccess->transactionExecutor(\'default\');', $body);
        self::assertStringContainsString('$__cacheTx = \\Archetype\\Database\\TransactionScope::activeHooks($__tx);', $body);
        self::assertStringContainsString('$__colCacheArg1_0 = ' . $ownerKey . ';', $body);
        self::assertStringContainsString(
            '$this->l2CollectionCacheEvict(' . var_export($relation, true) . ', $__colCacheKey1);',
            $body
        );
        self::assertStringNotContainsString('l2CollectionCacheEvictRelationRegion(', $body);
    }

    public function testDirectDetachStatementUsesTargetLookupWhenOnlyChildIdIsAvailable(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-relation-detach-collection-cache-lookup.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleDetachLookupCache/ExampleDetachLookupCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $detachBlock = $mapper->publicMethod('detachProjectByLookup');
        $this->assertStringContainsString('if (count($__targetLookupRows1) !== 1) {', $detachBlock);
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findProjectById($__targetLookupArg1_0);', $detachBlock);
        $this->assertStringContainsString('$__colCacheTargetLookupOldArg1_0 = $__targetLookupRow1[\'user_id\'] ?? null;', $detachBlock);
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
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-relation-detach-collection-cache-lookup.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleDetachLookupCache/ExampleDetachLookupCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $detachBatchBlock = $mapper->publicMethod('detachProjectsBatch');
        $this->assertStringContainsString('$__colCacheBatchItems1 = [];', $detachBatchBlock);
        $this->assertStringNotContainsString('$items =', $detachBatchBlock);
        $this->assertStringContainsString('foreach ($__colCacheBatchItems1 as $__colCacheBatchItem1) {', $detachBatchBlock);
        $this->assertStringContainsString('$this->dataAccess->detachProjectsBatch($__colCacheBatchItems1)', $detachBatchBlock);
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findProjectById($__targetLookupArg1_0);', $detachBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchTargetLookupArg1_0 = $__targetLookupRow1[\'user_id\'] ?? null;', $detachBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchKeys1 = [];', $detachBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchResolvedKey1 = $__colCacheBatchTargetLookupArg1_0 !== null ? $this->l2CollectionCacheKey(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleDetachLookupCache\\\\User::projects\', [\'userId\' => $__colCacheBatchTargetLookupArg1_0]) : null;', $detachBatchBlock);
        $this->assertStringContainsString('foreach ($__colCacheBatchKeys1 as $__colCacheBatchResolvedKey1) {', $detachBatchBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleDetachLookupCache\\\\User::projects\', $__colCacheBatchResolvedKey1);',
            $detachBatchBlock
        );
    }

    public function testDirectDeleteBatchStatementUsesTargetLookupPerItem(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-relation-delete-batch-collection-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleDeleteBatchCache/ExampleDeleteBatchCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $deleteBatchBlock = $mapper->publicMethod('deleteProjectsBatch');
        $this->assertStringContainsString('$__colCacheBatchItems1 = [];', $deleteBatchBlock);
        $this->assertStringNotContainsString('$items =', $deleteBatchBlock);
        $this->assertStringContainsString('foreach ($__colCacheBatchItems1 as $__colCacheBatchItem1) {', $deleteBatchBlock);
        $this->assertStringContainsString('$this->dataAccess->deleteProjectsBatch($__colCacheBatchItems1)', $deleteBatchBlock);
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findProjectById($__targetLookupArg1_0);', $deleteBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchTargetLookupArg1_0 = $__targetLookupRow1[\'user_id\'] ?? null;', $deleteBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchKeys1 = [];', $deleteBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchResolvedKey1 = $__colCacheBatchTargetLookupArg1_0 !== null ? $this->l2CollectionCacheKey(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleDeleteBatchCache\\\\User::projects\', [\'userId\' => $__colCacheBatchTargetLookupArg1_0]) : null;', $deleteBatchBlock);
        $this->assertStringContainsString('foreach ($__colCacheBatchKeys1 as $__colCacheBatchResolvedKey1) {', $deleteBatchBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleDeleteBatchCache\\\\User::projects\', $__colCacheBatchResolvedKey1);',
            $deleteBatchBlock
        );
    }

    public function testDirectUpdateBatchStatementUsesDualKeyInvalidationForReparent(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-relation-update-batch-collection-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleUpdateBatchCache/ExampleUpdateBatchCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $update = $mapper->publicMethod('updateProjectsBatch');
        self::assertStringContainsString('return $this->executeUpdateProjectsBatchDml($items);', $update);
        self::assertStringNotContainsString('$items =', $update);
        $updateBatchBlock = $mapper->privateMethod('executeUpdateProjectsBatchDml');
        $this->assertStringContainsString('$__colCacheBatchItems1 = [];', $updateBatchBlock);
        $this->assertStringNotContainsString('$items =', $updateBatchBlock);
        $this->assertStringContainsString('foreach ($__colCacheBatchItems1 as $__colCacheBatchItem1) {', $updateBatchBlock);
        $this->assertStringContainsString('$this->dataAccess->updateProjectsBatch($__colCacheBatchItems1)', $updateBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchTargetArg1_0 = \\Archetype\\Codegen\\Runtime\\PropertyAccessHelper::readDeclared($__colCacheBatchItem1, \'userId\');', $updateBatchBlock);
        $this->assertStringContainsString('$__targetLookupRows1 = $this->dataAccess->findProjectById($__targetLookupArg1_0);', $updateBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchTargetLookupArg1_0 = $__targetLookupRow1[\'user_id\'] ?? null;', $updateBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchKeys1 = [];', $updateBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchResolvedKey1 = $__colCacheBatchTargetArg1_0 !== null ? $this->l2CollectionCacheKey(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleUpdateBatchCache\\\\User::projects\', [\'userId\' => $__colCacheBatchTargetArg1_0]) : null;', $updateBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchResolvedKey1 = $__colCacheBatchTargetLookupArg1_0 !== null ? $this->l2CollectionCacheKey(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleUpdateBatchCache\\\\User::projects\', [\'userId\' => $__colCacheBatchTargetLookupArg1_0]) : null;', $updateBatchBlock);
        self::assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleUpdateBatchCache\\\\User::projects\', $__colCacheBatchResolvedKey1);',
            $updateBatchBlock
        );
        self::assertSame(2, substr_count($updateBatchBlock, '$__colCacheBatchKeys1[$__colCacheBatchResolvedKey1] = $__colCacheBatchResolvedKey1;'));
        self::assertStringContainsString('function () use ($__colCacheBatchKeys1): void {', $updateBatchBlock);
        self::assertStringNotContainsString('__colCacheByItem', $updateBatchBlock);
    }

    public function testDirectInsertBatchStatementUsesCurrentItemOwnerKey(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-relation-insert-batch-collection-cache.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleInsertBatchCache/ExampleInsertBatchCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $insertBatchBlock = $mapper->publicMethod('insertProjectsBatch');
        $this->assertStringContainsString('$__colCacheBatchItems1 = [];', $insertBatchBlock);
        $this->assertStringNotContainsString('$items =', $insertBatchBlock);
        $this->assertStringContainsString('foreach ($__colCacheBatchItems1 as $__colCacheBatchItem1) {', $insertBatchBlock);
        $this->assertStringContainsString('$this->dataAccess->insertProjectsBatch($__colCacheBatchItems1)', $insertBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchTargetArg1_0 = \\Archetype\\Codegen\\Runtime\\PropertyAccessHelper::readDeclared($__colCacheBatchItem1, \'userId\');', $insertBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchKeys1 = [];', $insertBatchBlock);
        $this->assertStringContainsString('$__colCacheBatchResolvedKey1 = $__colCacheBatchTargetArg1_0 !== null ? $this->l2CollectionCacheKey(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleInsertBatchCache\\\\User::projects\', [\'userId\' => $__colCacheBatchTargetArg1_0]) : null;', $insertBatchBlock);
        $this->assertStringContainsString(
            '$this->l2CollectionCacheEvict(\'Archetype\\\\Codegen\\\\Relations\\\\ExampleInsertBatchCache\\\\User::projects\', $__colCacheBatchResolvedKey1);',
            $insertBatchBlock
        );
    }

    public function testIdsOnlyCollectionEntryGeneratesTargetLookupRecoveryPlan(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-target-entity.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleTargetEntityCollectionCache/ExampleTargetEntityCollectionCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];
        $mapper = new GeneratedClassSource($mapperCode, $mapping->symbols->mapper);

        self::assertStringStartsWith(
            'private function l2CollectionCacheReadEntryIds(string $relationId, string $key, mixed $entry): ?array',
            $mapper->privateMethod('l2CollectionCacheReadEntryIds')
        );
        self::assertStringStartsWith(
            'private function l2CollectionCacheHydrateRows(string $relationId, array $ids): ?array',
            $mapper->privateMethod('l2CollectionCacheHydrateRows')
        );
        $lookup = $mapper->privateMethod('l2CollectionCacheLoadTargetRow');
        self::assertStringStartsWith('private function l2CollectionCacheLoadTargetRow(string $relationId, array $id): ?array', $lookup);
        self::assertStringContainsString("\$arg0 = \$id['id'];", $lookup);
        self::assertStringContainsString('$arg0 = (int)$arg0;', $lookup);
        self::assertStringContainsString('$this->dataAccess->getCommentById($arg0)', $lookup);
        self::assertStringContainsString('count($rows) === 1', $lookup);
        $this->assertStringContainsString("'targetType' => 'Archetype\\\\Codegen\\\\Post\\\\ExampleTargetEntityCollectionCache\\\\Comment'", $mapperCode);
        self::assertStringNotContainsString("'targetLookup' =>", $mapperCode);
        self::assertStringNotContainsString('$this->dataAccess->{$statementId}', $mapperCode);

        $findPostsBlock = $mapper->publicMethod('findPostsByUser');
        $this->assertStringContainsString('$this->l2CollectionCacheLoadRows(', $findPostsBlock);
        $this->assertStringContainsString('$this->l2CollectionCacheStoreRows(', $findPostsBlock);
    }

    public function testBatchCollectionReadThroughGeneratesPerOwnerCacheSplit(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-batch.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleBatchCollectionCache/ExampleBatchCollectionCacheMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $findPostsBlock = $mapper->publicMethod('findPostsByUser');
        $this->assertStringContainsString('unset($__relKeys1[$__owner]);', $findPostsBlock);
        $this->assertStringContainsString('$this->l2CollectionCacheLoadRows(\'Archetype\\\\Codegen\\\\Post\\\\ExampleBatchCollectionCache\\\\Post::comments\'', $findPostsBlock);
        $this->assertStringContainsString('$this->dataAccess->findCommentsByPosts($__chunk)', $findPostsBlock);
        $this->assertStringContainsString('$this->l2CollectionCacheStoreRows(\'Archetype\\\\Codegen\\\\Post\\\\ExampleBatchCollectionCache\\\\Post::comments\'', $findPostsBlock);
        $this->assertStringContainsString('$__row[\'post_id\']', $findPostsBlock);
        $this->assertStringContainsString('$__storeRows[$__owner][] = $__row;', $findPostsBlock);
    }
}
