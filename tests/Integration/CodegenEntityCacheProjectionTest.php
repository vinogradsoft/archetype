<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\L2CacheRuntime;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class ProjectionRecord
{
    public int $id;
    public string $label;
}

interface ProjectionRecords
{
    public function find(int $id): ProjectionRecord;
}

final class ProjectionGroup
{
    public int $id;
    public array $rows;
}

interface ProjectionRelations extends ProjectionRecords
{
    public function groups(): array;
    public function members(int $owner): array;
}

/** @group security */
final class CodegenEntityCacheProjectionTest extends TestCase
{
    public function testSharedRegionOnlySuppliesRowsForTheRequestedProjection(): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE records (id INTEGER PRIMARY KEY, label TEXT, display TEXT)');
        $db->insert("INSERT INTO records VALUES (1, 'full', 'public')");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $region = $cache->getEntityRegion('records');
        $queries = [];
        $db->setLogger(static function ($kind, $sql) use (&$queries): void { $queries[] = $sql; });
        $reader = static function (string $prefix, string $columns, bool $withLabel) use ($clients, $cache): \Closure {
            $field = $withLabel ? '<result property="label" column="label"/>' : '';
            $mapping = (new MappingCompiler())->compileXml(<<<XML
                <mapper namespace="Test\Generated\CacheProjection" classPrefix="{$prefix}" interface="Test\Integration\ProjectionRecords">
                  <resultMap id="Row" type="Test\Integration\ProjectionRecord" cacheUsage="nonstrict_read_write" cacheRegion="records">
                    <id property="id" column="id"/>{$field}
                  </resultMap>
                  <select id="find" lookup="primaryKey" resultMap="Row">SELECT {$columns} FROM records WHERE id = #{id}</select>
                </mapper>
                XML);
            GeneratedClasses::load((new StubGenerator())->generate($mapping));
            return static fn() => $mapping->symbols->registry::create($clients, new SessionContext(), $cache);
        };
        $narrow = $reader('Narrow', 'id', false);
        $wide = $reader('Wide', 'id, label', true);
        $display = $reader('Display', 'id, display AS label', true);
        self::assertSame(1, $narrow()->find(1)->id);
        self::assertSame('full', $wide()->find(1)->label);
        $runtime = new L2CacheRuntime(['display' => $display(), 'wide' => $wide()]);
        self::assertFalse($display()->containsEntity(ProjectionRecord::class, 1));
        self::assertTrue($runtime->containsEntity(ProjectionRecord::class, 1));
        self::assertSame('full', $wide()->find(1)->label);
        self::assertSame('public', $display()->find(1)->label);
        self::assertSame('public', $display()->find(1)->label);
        self::assertCount(3, $queries);
        $entry = $region->get('1');
        unset($entry['row']['label']);
        $region->put('1', $entry, 0);
        self::assertSame('public', $display()->find(1)->label);
        $entry = $region->get('1');
        unset($entry['meta']['projection']);
        $region->put('1', $entry, 0);
        self::assertSame('public', $display()->find(1)->label);
        self::assertCount(5, $queries);
    }

    public function testCollectionAndLookupWithDifferentSourcesForAnAliasCannotExchangeRows(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\CacheProjection" classPrefix="Relations" interface="Test\Integration\ProjectionRelations">
              <resultMap id="Group" type="Test\Integration\ProjectionGroup">
                <id property="id" column="id"/>
                <collection property="rows" column="id" select="members" cacheUsage="read_only" cacheRegion="groups.records"/>
              </resultMap>
              <resultMap id="Row" type="Test\Integration\ProjectionRecord" cacheUsage="nonstrict_read_write" cacheRegion="records">
                <id property="id" column="id"/>
                <result property="label" column="label"/>
              </resultMap>
              <select id="groups" resultMap="Group">SELECT 7 AS id</select>
              <select id="members" resultMap="Row">SELECT id, display AS label FROM records WHERE group_id = #{owner}</select>
              <select id="find" lookup="primaryKey" resultMap="Row">SELECT id, label FROM records WHERE id = #{id}</select>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE records (id INTEGER PRIMARY KEY, label TEXT, display TEXT, group_id INTEGER)');
        $db->insert("INSERT INTO records VALUES (1, 'full', 'public', 7)");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $reader = static fn() => $mapping->symbols->registry::create($clients, new SessionContext(), $cache);
        $queries = [];
        $db->setLogger(static function ($kind, $sql) use (&$queries): void { $queries[] = $sql; });
        self::assertSame('public', $reader()->groups()[0]->rows[0]->label);
        self::assertSame('full', $reader()->find(1)->label);
        self::assertSame('public', $reader()->groups()[0]->rows[0]->label);
        self::assertSame('public', $reader()->groups()[0]->rows[0]->label);
        self::assertCount(6, $queries);
        $cache->getEntityRegion('records')->evictAll();
        self::assertSame('public', $reader()->groups()[0]->rows[0]->label);
        self::assertCount(8, $queries);
    }
}
