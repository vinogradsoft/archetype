<?php
declare(strict_types=1);

namespace Test\Integration\MixedCache;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\ConcurrentRegion;
use Archetype\Cache\L2CacheFactory;
use Archetype\Cache\L2CacheLogger;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Generated\MixedCache\MixedCacheRegistry;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class Owner
{
    public int $id;
    public array $posts = [];
    public array $tags = [];
    public array $links = [];
}

final class Post
{
    public int $id;
}

final class Tag
{
    public int $id;
}

final class Link
{
    public int $id;
}

interface Queries
{
    public function load(int $owner): ?Owner;
    public function posts(int $owner): array;
    public function tags(int $owner): array;
    public function links(int $owner): array;
    public function postById(int $id): ?Post;
    public function tagById(int $id): ?Tag;
}

/** @requires extension pdo_sqlite */
final class CodegenMixedCollectionCacheTest extends TestCase
{
    protected function setUp(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\MixedCache" interface="Test\Integration\MixedCache\Queries">
  <resultMap id="Owner" type="Test\Integration\MixedCache\Owner">
    <id property="id" column="id"/>
    <collection property="posts" select="posts" column="id" cacheUsage="read_write" cacheRegion="z.shared"/>
    <collection property="tags" select="tags" column="id" cacheUsage="read_write" cacheRegion="z.shared"/>
    <collection property="links" select="links" column="id" cacheUsage="read_write" cacheRegion="a.links"/>
  </resultMap>
  <resultMap id="Post" type="Test\Integration\MixedCache\Post" cacheUsage="read_write" cacheRegion="posts">
    <id property="id" column="id"/>
  </resultMap>
  <resultMap id="Tag" type="Test\Integration\MixedCache\Tag"><id property="id" column="id"/></resultMap>
  <resultMap id="Link" type="Test\Integration\MixedCache\Link"><id property="id" column="id"/></resultMap>
  <select id="load" resultMap="Owner">SELECT #{owner} AS id /* owner */</select>
  <select id="posts" resultMap="Post">SELECT id FROM posts WHERE owner_id = #{owner} /* posts */</select>
  <select id="tags" resultMap="Tag">SELECT id FROM tags WHERE owner_id = #{owner} /* tags */</select>
  <select id="links" resultMap="Link">SELECT 33 AS id WHERE #{owner} = 1 /* links */</select>
  <select id="postById" resultMap="Post" lookup="cache">SELECT id FROM posts WHERE id = #{id} /* postById */</select>
  <select id="tagById" resultMap="Tag" lookup="cache">SELECT id FROM tags WHERE id = #{id} /* tagById */</select>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    public function testOnlyTheAvailableSourcesAreUsedForEachCollection(): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE posts (id INTEGER PRIMARY KEY, owner_id INTEGER)');
        $db->update('CREATE TABLE tags (id INTEGER PRIMARY KEY, owner_id INTEGER)');
        $db->insert('INSERT INTO posts VALUES (11, 1)');
        $db->insert('INSERT INTO tags VALUES (22, 1)');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $calls = $evictions = [];
        $db->setLogger(static function (string $kind, string $sql) use (&$calls): void {
            preg_match('~/\* (\w+) \*/~', $sql, $matches);
            $calls[] = $matches[1] ?? $sql;
        });
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $logger = $this->createStub(L2CacheLogger::class);
        $logger->method('evictRegion')->willReturnCallback(static function (string $name) use (&$evictions): void {
            $evictions[] = $name;
        });
        $read = static function (int $id, array $expected) use ($clients, $cache, $logger, &$calls) {
            $calls = [];
            $mapper = MixedCacheRegistry::create($clients, new SessionContext(), $cache, $logger);
            $owner = $mapper->load($id);
            self::assertSame($id === 1 ? [[11], [22], [33]] : [[], [], []], [
                array_column($owner->posts, 'id'), array_column($owner->tags, 'id'), array_column($owner->links, 'id'),
            ]);
            self::assertSame($expected, $calls);
            return $mapper;
        };

        $read(1, ['owner', 'posts', 'tags', 'links']);
        $mapper = $read(1, ['owner', 'tagById', 'links']);
        $mapper->evictEntity(Post::class, 11);
        $read(1, ['owner', 'postById', 'tagById', 'links']);
        $read(1, ['owner', 'tagById', 'links']);

        $read(2, ['owner', 'posts', 'tags', 'links']);
        $read(2, ['owner']);
        self::assertSame(['a.links', 'z.shared'], $mapper->collectionCacheRegions());
        $mapper->evictAllRegions();
        self::assertEqualsCanonicalizing(['posts', 'a.links', 'z.shared'], $evictions);
        $read(1, ['owner', 'posts', 'tags', 'links']);
    }

    public function testFailedEvictionIsAttemptedOnceAndOtherRegionsAreStillCleared(): void
    {
        $shared = $this->createMock(ConcurrentRegion::class);
        $shared->method('getName')->willReturn('z.shared');
        $shared->expects(self::once())->method('evictAll')->willThrowException(new \RuntimeException('Unavailable'));
        $other = $this->createMock(ConcurrentRegion::class);
        $other->method('getName')->willReturn('a.links');
        $other->expects(self::once())->method('evictAll');

        $cache = $this->createStub(L2CacheFactory::class);
        $cache->method('getEntityRegion')->willReturn((new ArrayL2CacheFactory(new RegionsConfiguration()))->getEntityRegion('posts'));
        $cache->method('getCollectionRegion')->willReturnMap([['z.shared', $shared], ['a.links', $other]]);
        MixedCacheRegistry::create(new ClientRegistry(), new SessionContext(), $cache)->evictAllRegions();
    }
}
