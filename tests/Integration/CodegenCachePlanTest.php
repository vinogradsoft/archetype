<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\L2CacheApi;
use Archetype\Cache\L2CacheFactory;
use Archetype\Cache\Region;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Post\ExampleNestedCache\Comment;
use Archetype\Codegen\Post\ExampleNestedCache\Post;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use PHPUnit\Framework\TestCase;
use Test\Support\SqliteAccess;

interface CachePlanQueries
{
    /** @return Post[] */
    public function posts(int $userId): array;

    /** @return Comment[] */
    public function comments(int $postId): array;

    public function findComment(int $id): ?Comment;
}

/** @requires extension pdo_sqlite */
final class CodegenCachePlanTest extends TestCase
{
    public static function configurations(): iterable
    {
        for ($mask = 0; $mask < 8; ++$mask) {
            $names = [];
            foreach ([1 => 'query', 2 => 'entity', 4 => 'collection'] as $flag => $name) {
                if ($mask & $flag) {
                    $names[] = $name;
                }
            }
            yield implode(' + ', $names) ?: 'disabled' => [(bool) ($mask & 1), (bool) ($mask & 2), (bool) ($mask & 4)];
        }
    }

    /** @dataProvider configurations */
    public function testOnlyRequiredServicesAreWiredAndUsed(bool $query, bool $entity, bool $collection): void
    {
        $prefix = $this->generate($query, $entity, $collection);
        $enabled = $query || $entity || $collection;
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE comments (id INTEGER PRIMARY KEY, post_id INTEGER)');
        $db->insert('INSERT INTO comments VALUES (10, 1), (11, 1)');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $factory = new ArrayL2CacheFactory(new RegionsConfiguration());
        $registry = $prefix . 'Registry';
        $args = $enabled ? [$clients, $factory] : [$clients];
        $mapper = $registry::create(...$args);
        $calls = [];
        $db->setLogger(static function (string $kind, string $sql) use (&$calls): void {
            $calls[] = $sql;
        });
        $read = static fn($mapper) => array_column($mapper->posts(7)[0]->comments, 'id');
        self::assertSame([11, 10], $read($mapper));
        self::assertCount(2, $calls);
        $calls = [];
        self::assertSame([11, 10], $read($registry::create(...$args)));
        // Without an entity region, cached IDs must be reloaded using the mapped primary key select.
        self::assertCount(($query ? 0 : 1) + ($collection ? ($entity ? 0 : 2) : 1), $calls);

        self::assertSame($enabled, $mapper instanceof L2CacheApi);
        if ($enabled) {
            self::assertSame($query ? ['posts.query'] : [], $mapper->queryCacheRegions());
            self::assertSame($entity ? ['comments'] : [], $mapper->entityCacheRegions());
            self::assertSame($collection ? ['posts.comments'] : [], $mapper->collectionCacheRegions());
            // A regular list select does not populate the primary key cache by itself.
            self::assertSame(11, $registry::create(...$args)->findComment(11)?->id);
            self::assertSame($entity, $mapper->containsEntity(Comment::class, 11));
            self::assertSame($collection, $mapper->containsCollection(Post::class . '::comments', ['postId' => 1]));
            self::assertFalse($mapper->containsEntity('Unknown', 1));
            self::assertFalse($mapper->containsCollection('Unknown', []));
            $mapper->evictAllRegions();
            self::assertFalse($mapper->containsEntity(Comment::class, 11));
            self::assertFalse($mapper->containsCollection(Post::class . '::comments', ['postId' => 1]));
            $calls = [];
            self::assertSame([11, 10], $read($registry::create(...$args)));
            self::assertCount(2, $calls);
        }

        self::assertSame($enabled ? 3 : 1, (new \ReflectionMethod($registry, 'create'))->getNumberOfParameters());
        self::assertSame($query ? 3 : 1, (new \ReflectionMethod($prefix . 'DataAccess', '__construct'))->getNumberOfParameters());
        self::assertSame($entity || $collection ? 4 : 2, (new \ReflectionMethod($mapper, '__construct'))->getNumberOfParameters());
    }

    public function testTemporaryFactoryFailureDoesNotBreakReadsOrDisableTheNextAttempt(): void
    {
        $registry = $this->generate(false, true, true) . 'Registry';
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE comments (id INTEGER PRIMARY KEY, post_id INTEGER)');
        $db->insert('INSERT INTO comments VALUES (11, 1)');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $real = new ArrayL2CacheFactory(new RegionsConfiguration());
        $factory = $this->createStub(L2CacheFactory::class);
        $factory->method('getRegionsConfiguration')->willReturn($real->getRegionsConfiguration());
        $available = false;
        foreach (['getEntityRegion', 'getCollectionRegion'] as $method) {
            $factory->method($method)->willReturnCallback(
                static function (string $name) use (&$available, $real, $method): Region {
                    if (!$available) {
                        throw new \RuntimeException('temporarily unavailable');
                    }
                    return $real->$method($name);
                }
            );
        }
        $mapper = $registry::create($clients, $factory);
        self::assertSame(11, $mapper->posts(7)[0]->comments[0]->id);
        self::assertSame(11, $registry::create($clients, $factory)->findComment(11)?->id);
        $mapper->evictAllRegions();
        self::assertFalse($mapper->containsCollection(Post::class . '::comments', ['postId' => 1]));
        $available = true;
        $registry::create($clients, $factory)->posts(7);
        self::assertTrue($mapper->containsEntity(Comment::class, 11));
        self::assertTrue($mapper->containsCollection(Post::class . '::comments', ['postId' => 1]));
    }

    public function testInvalidReadWriteRegionStillFailsAsAConfigurationError(): void
    {
        $registry = $this->generate(false, true, false) . 'Registry';
        $factory = $this->createStub(L2CacheFactory::class);
        $region = $this->createStub(Region::class);
        $region->method('getName')->willReturn('comments');
        $factory->method('getEntityRegion')->willReturn($region);
        $mapper = $registry::create(new ClientRegistry(), $factory);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Cache region 'comments' must implement ConcurrentRegion");
        $mapper->containsEntity(Comment::class, 11);
    }

    private function generate(bool $query, bool $entity, bool $collection): string
    {
        $name = 'Wiring' . (int) $query . (int) $entity . (int) $collection;
        $queryCache = $query ? 'cacheTtl="30" cacheRegion="posts.query"' : '';
        $entityCache = $entity ? 'cacheUsage="read_write" cacheRegion="comments"' : '';
        $collectionCache = $collection ? 'cacheUsage="read_write" cacheRegion="posts.comments"' : '';
        $xml = <<<XML
<mapper namespace="Test\\Generated\\{$name}" interface="Test\\Integration\\CachePlanQueries">
  <resultMap id="Comment" type="Archetype\\Codegen\\Post\\ExampleNestedCache\\Comment" {$entityCache}>
    <id property="id" column="id"/>
    <result property="postId" column="post_id"/>
  </resultMap>
  <resultMap id="Post" type="Archetype\\Codegen\\Post\\ExampleNestedCache\\Post">
    <id property="id" column="id"/>
    <collection property="comments" select="comments" column="id" {$collectionCache}/>
  </resultMap>
  <select id="posts" resultMap="Post" {$queryCache}>SELECT 1 AS id WHERE #{userId} = 7</select>
  <select id="comments" resultMap="Comment">
    SELECT id, post_id FROM comments WHERE post_id = #{postId} ORDER BY id DESC
  </select>
  <select id="findComment" lookup="primaryKey" resultMap="Comment">SELECT id, post_id FROM comments WHERE id = #{id}</select>
</mapper>
XML;
        $mapping = (new MappingCompiler())->compileXml($xml);
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
        return "Test\\Generated\\{$name}\\{$name}";
    }
}
