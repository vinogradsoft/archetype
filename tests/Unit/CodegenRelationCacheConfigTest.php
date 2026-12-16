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
<mapper namespace="App\Safe" interface="Test\Unit\CachedOwnerItems">
  <resultMap id="PostMap" type="App\Entity\Post">
    <id property="id" column="id"/>
    <collection property="comments" select="comments" column="id" cacheUsage="READ_ONLY" cacheRegion="posts.comments"/>
  </resultMap>
  <resultMap id="CommentMap" type="App\Entity\Comment">
    <id property="id" column="id"/>
  </resultMap>
  <select id="comments" resultMap="CommentMap">SELECT id FROM comments WHERE post_id = #{id}</select>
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
<mapper namespace="App\Safe" interface="Test\Unit\CachedOwnerItems">
  <resultMap id="PostMap" type="App\Entity\Post">
    <id property="id" column="id"/>
    <collection property="comments" select="comments" column="id" cacheUsage="nonstrict-read-write"/>
  </resultMap>
  <resultMap id="CommentMap" type="App\Entity\Comment">
    <id property="id" column="id"/>
  </resultMap>
  <select id="comments" resultMap="CommentMap">SELECT id FROM comments WHERE post_id = #{id}</select>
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

    public static function unsupportedCacheDefinitions(): iterable
    {
        yield 'association' => [
            '<association property="owner" select="find" column="id" cacheUsage="read_write"/>',
            '<select id="find" resultMap="Item">SELECT id FROM items WHERE id = #{id}</select>',
            'cacheUsage requires a collection with select',
        ];
        yield 'joined collection' => [
            '<collection property="items" resultMap="Item" columnPrefix="i_" cacheUsage="read_only"/>',
            '',
            'cacheUsage requires a collection with select',
        ];
        yield 'scalar result' => [
            '<collection property="items" select="find" column="id" cacheUsage="read_only"/>',
            '<select id="find" resultType="array">SELECT id FROM items WHERE owner_id = #{id}</select>',
            'requires a select with resultMap',
        ];
        yield 'stream' => [
            '<collection property="items" select="find" column="id" cacheUsage="read_only"/>',
            '<select id="find" resultMap="Item" stream="true">SELECT id FROM items WHERE owner_id = #{id}</select>',
            'cannot use streaming select',
        ];
        yield 'different batch target' => [
            '<collection property="items" select="find" column="id" cacheUsage="read_only" batch="true" selectBatchId="batch"/>',
            '<select id="find" resultMap="Item">SELECT id FROM items WHERE owner_id = #{id}</select>'
            . '<select id="batch" resultMap="Parent">SELECT id FROM parents WHERE id IN (#{ids})</select>',
            'must use the same resultMap',
        ];
        yield 'hydrator collision' => [
            '<collection property="items" select="find" column="id" cacheUsage="read_only"/>',
            '<select id="find" resultMap="Item">SELECT id FROM items WHERE owner_id = #{id}</select>'
            . '<select id="hydrateFindResult" resultType="array">SELECT 1</select>',
            'relation row hydrator',
        ];
    }

    /** @dataProvider unsupportedCacheDefinitions */
    public function testInvalidCacheDefinitionFailsBeforeCodeGeneration(string $relation, string $sql, string $reason): void
    {
        $xml = <<<XML
<mapper namespace="App\\Example">
  <resultMap id="Parent" type="App\\Entity\\Owner"><id property="id" column="id"/>{$relation}</resultMap>
  <resultMap id="Item" type="App\\Entity\\Item"><id property="id" column="id"/></resultMap>
  {$sql}
</mapper>
XML;
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage($reason);
        (new MapperXmlParser())->parseString($xml);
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

interface CachedOwnerItems
{
    public function comments(int $id): array;
}
