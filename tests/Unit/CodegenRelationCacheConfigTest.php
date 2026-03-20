<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenRelationCacheConfigTest extends TestCase
{
    public function testCollectionCacheConfigIsParsedWithExplicitRegion(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="PostMap" type="App\Entity\Post">
    <id property="id" column="id"/>
    <collection property="comments" resultMap="CommentMap" columnPrefix="comment_" cacheUsage="READ_ONLY" cacheRegion="posts.comments"/>
  </resultMap>
  <resultMap id="CommentMap" type="App\Entity\Comment">
    <id property="id" column="id"/>
  </resultMap>
</mapper>
XML;

        $mapper = $parser->parseString($xml);
        $postMap = $mapper->getResultMap('PostMap');

        $this->assertNotNull($postMap);
        $relations = $postMap->getCollections();
        $this->assertCount(1, $relations);
        $this->assertTrue($relations[0]->hasCache());
        $this->assertSame(RelationMapIr::CACHE_USAGE_READ_ONLY, $relations[0]->getCacheUsage());
        $this->assertSame('posts.comments', $relations[0]->getCacheRegion());
    }

    public function testCollectionCacheRegionDefaultsToOwnerTypeAndProperty(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="PostMap" type="App\Entity\Post">
    <id property="id" column="id"/>
    <collection property="comments" resultMap="CommentMap" columnPrefix="comment_" cacheUsage="nonstrict-read-write"/>
  </resultMap>
  <resultMap id="CommentMap" type="App\Entity\Comment">
    <id property="id" column="id"/>
  </resultMap>
</mapper>
XML;

        $mapper = $parser->parseString($xml);
        $postMap = $mapper->getResultMap('PostMap');

        $this->assertNotNull($postMap);
        $relations = $postMap->getCollections();
        $this->assertCount(1, $relations);
        $this->assertSame(RelationMapIr::CACHE_USAGE_NONSTRICT_READ_WRITE, $relations[0]->getCacheUsage());
        $this->assertSame('App\Entity\Post.comments', $relations[0]->getCacheRegion());
    }

    public function testAssociationCacheRegionDefaultsToOwnerTypeAndProperty(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="PostMap" type="App\Entity\Post">
    <id property="id" column="id"/>
    <association property="author" resultMap="UserMap" columnPrefix="author_" cacheUsage="read-write"/>
  </resultMap>
  <resultMap id="UserMap" type="App\Entity\User">
    <id property="id" column="id"/>
  </resultMap>
</mapper>
XML;

        $mapper = $parser->parseString($xml);
        $postMap = $mapper->getResultMap('PostMap');

        $this->assertNotNull($postMap);
        $relations = $postMap->getAssociations();
        $this->assertCount(1, $relations);
        $this->assertSame(RelationMapIr::CACHE_USAGE_READ_WRITE, $relations[0]->getCacheUsage());
        $this->assertSame('App\Entity\Post.author', $relations[0]->getCacheRegion());
    }

    public function testRelationCacheRegionRequiresCacheUsage(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="PostMap" type="App\Entity\Post">
    <id property="id" column="id"/>
    <collection property="comments" resultMap="CommentMap" columnPrefix="comment_" cacheRegion="posts.comments"/>
  </resultMap>
  <resultMap id="CommentMap" type="App\Entity\Comment">
    <id property="id" column="id"/>
  </resultMap>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('cacheRegion requires cacheUsage');
        $parser->parseString($xml);
    }

    public function testRelationCacheUsageMustBeSupported(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="PostMap" type="App\Entity\Post">
    <id property="id" column="id"/>
    <collection property="comments" resultMap="CommentMap" columnPrefix="comment_" cacheUsage="strict"/>
  </resultMap>
  <resultMap id="CommentMap" type="App\Entity\Comment">
    <id property="id" column="id"/>
  </resultMap>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Unsupported cacheUsage');
        $parser->parseString($xml);
    }

    public function testCachedCollectionRejectsRowJoinedNestedTargetResultMap(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe">
  <resultMap id="UserMap" type="App\Entity\User">
    <id property="id" column="id"/>
  </resultMap>
  <resultMap id="CommentMap" type="App\Entity\Comment">
    <id property="id" column="id"/>
    <association property="author" resultMap="UserMap" columnPrefix="author_"/>
  </resultMap>
  <resultMap id="PostMap" type="App\Entity\Post">
    <id property="id" column="id"/>
    <collection property="comments" select="findCommentsByPost" column="id" cacheUsage="read_only"/>
  </resultMap>
  <select id="findCommentsByPost" resultMap="CommentMap">
    SELECT c.id, u.id AS author_id
    FROM comments c
    LEFT JOIN users u ON u.id = c.user_id
    WHERE c.post_id = #{id}
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage(
            "cached collection relation 'PostMap.comments' requires target resultMap 'CommentMap' to use select-based nested relations only"
        );
        $parser->parseString($xml);
    }

    public function testCollectionBatchDeleteAndDetachMayUseResultMapAlongsideSelect(): void
    {
        $parser = new MapperXmlParser();
        $deleteMapper = $parser->parseFile(dirname(__DIR__, 2) . '/tests/fixtures/xml/codegen/codegen-relation-delete-batch-collection-cache.xml');
        $deleteOwnerMap = $deleteMapper->getResultMap('UserMap');

        $this->assertNotNull($deleteOwnerMap);
        $deleteRelations = $deleteOwnerMap->getCollections();
        $this->assertCount(1, $deleteRelations);
        $this->assertSame('deleteProjectsBatch', $deleteRelations[0]->getDeleteBatchId());
        $this->assertSame('findProjectsByUser', $deleteRelations[0]->getSelectId());
        $this->assertSame('ProjectMap', $deleteRelations[0]->getResultMapId());

        $detachMapper = $parser->parseFile(dirname(__DIR__, 2) . '/tests/fixtures/xml/codegen/codegen-relation-detach-collection-cache-lookup.xml');
        $detachOwnerMap = $detachMapper->getResultMap('UserMap');

        $this->assertNotNull($detachOwnerMap);
        $detachRelations = $detachOwnerMap->getCollections();
        $this->assertCount(1, $detachRelations);
        $this->assertSame('detachProjectsBatch', $detachRelations[0]->getDetachBatchId());
        $this->assertSame('findProjectsByUser', $detachRelations[0]->getSelectId());
        $this->assertSame('ProjectMap', $detachRelations[0]->getResultMapId());

        $updateMapper = $parser->parseFile(dirname(__DIR__, 2) . '/tests/fixtures/xml/codegen/codegen-relation-update-batch-collection-cache.xml');
        $updateOwnerMap = $updateMapper->getResultMap('UserMap');

        $this->assertNotNull($updateOwnerMap);
        $updateRelations = $updateOwnerMap->getCollections();
        $this->assertCount(1, $updateRelations);
        $this->assertSame('updateProjectsBatch', $updateRelations[0]->getUpdateBatchId());
        $this->assertSame('findProjectsByUser', $updateRelations[0]->getSelectId());
        $this->assertSame('ProjectMap', $updateRelations[0]->getResultMapId());

        $insertMapper = $parser->parseFile(dirname(__DIR__, 2) . '/tests/fixtures/xml/codegen/codegen-relation-insert-batch-collection-cache.xml');
        $insertOwnerMap = $insertMapper->getResultMap('UserMap');

        $this->assertNotNull($insertOwnerMap);
        $insertRelations = $insertOwnerMap->getCollections();
        $this->assertCount(1, $insertRelations);
        $this->assertSame('insertProjectsBatch', $insertRelations[0]->getInsertBatchId());
        $this->assertSame('findProjectsByUser', $insertRelations[0]->getSelectId());
        $this->assertSame('ProjectMap', $insertRelations[0]->getResultMapId());
    }
}
