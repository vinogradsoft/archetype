<?php
declare(strict_types=1);

namespace Test\Integration\GraphInheritance;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

class Asset
{
    public int $id;
    public string $kind = 'asset';
    public string $title;
}

final class Illustration extends Asset
{
    public string $kind = 'image';
    public string $caption;
    public ?Gallery $gallery = null;
}

final class Preview extends Asset
{
    public string $kind = 'preview';
}

final class Gallery
{
    /** @param list<Asset> $assets */
    public function __construct(public int $id, public array $assets) {}
}

final class Exhibition
{
    public function __construct(public int $id, public Gallery $gallery) {}
}

interface Repository
{
    public function addGallery(int $id): void;
    public function removeGallery(int $id): void;
    public function find(int $id): Asset;
    public function addAsset(Asset $asset): void;
    public function addIllustration(Illustration $image): void;
    public function editAsset(Asset $asset, array $fields): void;
    public function editIllustration(Illustration $image, array $fields): void;
    public function removeAsset(int $id): void;
    public function removeIllustration(int $id): void;
}

interface BatchRepository extends Repository
{
    public function addAssets(array $items): void;
}

/** @requires extension pdo_sqlite */
final class CodegenWriteGraphInheritanceTest extends TestCase
{
    private PdoClient $db;
    private AssetsMapper $mapper;
    private MapperRegistry $registry;
    private ArrayL2CacheFactory $cache;
    private ClientRegistry $clients;

    private const string XML = <<<'XML'
            <mapper namespace="Test\Integration\GraphInheritance" classPrefix="Assets" interface="Test\Integration\GraphInheritance\Repository">
              <resultMap id="Exhibition" type="Test\Integration\GraphInheritance\Exhibition">
                <id property="id" column="id"/>
                <association property="gallery" resultMap="Gallery" ownership="owned" columnPrefix="gallery_"/>
              </resultMap>
              <resultMap id="Gallery" type="Test\Integration\GraphInheritance\Gallery" insert="addGallery" delete="removeGallery">
                <id property="id" column="id"/>
                <collection property="assets" resultMap="Asset" ownership="owned" columnPrefix="asset_" orphanRemoval="true"/>
              </resultMap>
              <resultMap id="Asset" type="Test\Integration\GraphInheritance\Asset" insert="addAsset" update="editAsset"
                         delete="removeAsset" cacheUsage="nonstrict_read_write" cacheRegion="assets">
                <id property="id" column="id"/>
                <result property="kind" column="kind"/>
                <result property="title" column="title"/>
                <discriminator column="kind" default="base">
                  <case value="image" resultMap="Illustration"/>
                  <case value="preview" resultMap="Preview"/>
                </discriminator>
              </resultMap>
              <resultMap id="Illustration" type="Test\Integration\GraphInheritance\Illustration" insert="addIllustration" update="editIllustration" delete="removeIllustration">
                <id property="id" column="id"/>
                <result property="kind" column="kind"/>
                <result property="title" column="title"/>
                <result property="caption" column="caption"/>
              </resultMap>
              <resultMap id="Preview" type="Test\Integration\GraphInheritance\Preview">
                <id property="id" column="id"/>
                <result property="kind" column="kind"/>
                <result property="title" column="title"/>
              </resultMap>
              <insert id="addGallery">INSERT INTO galleries VALUES (#{id})</insert>
              <delete id="removeGallery">DELETE FROM galleries WHERE id = #{id}</delete>
              <select id="find" resultMap="Asset" lookup="primaryKey">SELECT * FROM assets WHERE id = #{id}</select>
              <insert id="addAsset">INSERT INTO assets (id, kind, title) VALUES (#{asset.id}, #{asset.kind}, #{asset.title})</insert>
              <insert id="addIllustration">
                INSERT INTO assets (id, kind, title, caption) VALUES (#{image.id}, #{image.kind}, #{image.title}, #{image.caption})
              </insert>
              <update id="editAsset">
                UPDATE assets <set><if test="fields.title">title = #{asset.title},</if></set> WHERE id = #{asset.id}
              </update>
              <update id="editIllustration">
                UPDATE assets
                <set>
                  <if test="fields.title">title = #{image.title},</if>
                  <if test="fields.caption">caption = #{image.caption},</if>
                </set>
                WHERE id = #{image.id}
              </update>
              <delete id="removeAsset">DELETE FROM assets WHERE id = #{id} AND kind = 'asset'</delete>
              <delete id="removeIllustration">DELETE FROM assets WHERE id = #{id} AND kind = 'image'</delete>
            </mapper>
            XML;

    public static function setUpBeforeClass(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    protected function setUp(): void
    {
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->db->update('CREATE TABLE galleries (id INTEGER PRIMARY KEY)');
        $this->db->update('CREATE TABLE assets (id INTEGER PRIMARY KEY, kind TEXT, title TEXT, caption TEXT)');
        $this->db->insert("INSERT INTO assets VALUES (1, 'image', 'one', 'first'), (2, 'asset', 'two', NULL), (3, 'preview', 'three', NULL)");
        $this->clients = new ClientRegistry();
        $this->clients->register('default', fn() => $this->db);
        $this->cache = new ArrayL2CacheFactory(new RegionsConfiguration(0));
        $this->mapper = AssetsRegistry::create($this->clients, new SessionContext(), $this->cache);
        $this->registry = new MapperRegistry([
            Asset::class => $this->mapper,
            Illustration::class => $this->mapper,
            Gallery::class => $this->mapper,
        ], $this->mapper->sessionContext());
        $this->registry->getMapper(Illustration::class);
    }

    public function testInsertAndSnapshotUseTheSameConcreteMap(): void
    {
        $entry = new Illustration();
        $entry->id = 4;
        $entry->title = 'four';
        $entry->caption = 'new';
        $this->mapper->insertGraph($entry);
        self::assertSame('new', $this->db->select('SELECT caption FROM assets WHERE id = 4')[0]['caption']);
        self::assertSame('new', $this->registry->getSnapshotMap()->get(Asset::class, '4')['caption']);
        self::assertSame($entry, $this->registry->getIdentityMap()->get(Asset::class, '4'));
    }

    public function testFullUpdateWritesChildFieldsAndTheConcreteBaseStillWorks(): void
    {
        $asset = $this->mapper->find(2);
        self::assertSame(Asset::class, $asset::class);
        $asset->title = 'new base';
        $this->mapper->updateGraph($asset);
        self::assertSame('new base', $this->db->select('SELECT title FROM assets WHERE id = 2')[0]['title']);
        $image = $this->mapper->find(1);
        $image->caption = 'updated';
        $this->mapper->updateGraph($image);
        self::assertSame('updated', $this->db->select('SELECT caption FROM assets WHERE id = 1')[0]['caption']);
    }

    public function testDirtyCheckingDoesNotLoseAChildOnlyField(): void
    {
        $image = $this->mapper->find(1);
        self::assertInstanceOf(Illustration::class, $image);
        $image->caption = 'edited';
        (new UnitOfWork($this->registry, $this->db->getTransactionManager()))->flush();
        self::assertSame('edited', $this->db->select('SELECT caption FROM assets WHERE id = 1')[0]['caption']);
        self::assertSame('edited', $this->registry->getSnapshotMap()->get(Asset::class, '1')['caption']);
    }

    public function testDeleteUsesTheSubtypeStatement(): void
    {
        $this->mapper->deleteGraph($this->mapper->find(1));
        self::assertSame([], $this->db->select('SELECT 1 FROM assets WHERE id = 1'));
    }

    public static function subtypeWrites(): iterable
    {
        yield 'update' => ['updateGraph'];
        yield 'delete' => ['deleteGraph'];
    }

    /** @dataProvider subtypeWrites */
    public function testSubtypeWriteKeepsUnrelatedLookupChanges(string $operation): void
    {
        $image = $this->mapper->find(1);
        $other = $this->mapper->find(2);
        $other->title = 'pending';
        $this->mapper->{$operation}($image);
        self::assertSame($other, $this->mapper->find(2));
        (new UnitOfWork($this->registry, $this->db->getTransactionManager()))->flush();
        self::assertSame('pending', $this->db->select('SELECT title FROM assets WHERE id = 2')[0]['title']);
    }

    public function testSubtypeUpdateInvalidatesTheRootCacheAfterCommit(): void
    {
        $image = $this->mapper->find(1);
        self::assertTrue($this->mapper->containsEntity(Asset::class, 1));
        $image->caption = 'new caption';
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        try {
            $this->mapper->updateGraph($image, ['caption' => true]);
            self::assertTrue($this->mapper->containsEntity(Asset::class, 1));
        } finally {
            $tx->commit();
        }
        $next = AssetsRegistry::create($this->clients, new SessionContext(), $this->cache);
        self::assertSame('new caption', $next->find(1)->caption);
    }

    public function testSubtypeDeleteEvictsOnlyItsSharedCacheKey(): void
    {
        $this->mapper->find(2);
        $this->mapper->deleteGraph($this->mapper->find(1));
        self::assertTrue($this->mapper->containsEntity(Asset::class, 2));
        self::assertFalse($this->mapper->containsEntity(Asset::class, 1));
    }

    public function testRolledBackSubtypeWriteLeavesTheOriginalCacheEntry(): void
    {
        $image = $this->mapper->find(1);
        $image->caption = 'temporary';
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        try {
            $this->mapper->updateGraph($image);
        } finally {
            $tx->rollBack();
        }
        self::assertTrue($this->mapper->containsEntity(Asset::class, 1));
        $next = AssetsRegistry::create($this->clients, new SessionContext(), $this->cache);
        self::assertSame('first', $next->find(1)->caption);
    }

    public function testReadWriteCacheRefreshesThroughTheRootLookup(): void
    {
        $mapping = (new MappingCompiler())->compileXml(str_replace(
            ['classPrefix="Assets"', 'nonstrict_read_write'], ['classPrefix="Refresh"', 'read_write'], self::XML
        ));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $mapper = RefreshRegistry::create($this->clients, new SessionContext(), $this->cache);
        $image = $mapper->find(1);
        $image->caption = 'refreshed';
        $mapper->updateGraph($image);
        self::assertTrue($mapper->containsEntity(Asset::class, 1));
        $next = RefreshRegistry::create($this->clients, new SessionContext(), $this->cache);
        self::assertSame('refreshed', $next->find(1)->caption);
    }

    public function testDirectWriteEvictsTheRootCacheRegion(): void
    {
        $image = $this->mapper->find(1);
        $this->mapper->find(2);
        $image->caption = 'directly';
        $this->mapper->editIllustration($image, ['caption' => true]);
        self::assertFalse($this->mapper->containsEntity(Asset::class, 2));
        $next = AssetsRegistry::create($this->clients, new SessionContext(), $this->cache);
        self::assertSame('directly', $next->find(1)->caption);
    }

    public function testOwnedCollectionCannotWriteAnUndeclaredVariantThroughTheBaseMap(): void
    {
        $xml = preg_replace('~<discriminator .*?</discriminator>~s', '', self::XML);
        $mapping = (new MappingCompiler())->compileXml(str_replace('classPrefix="Assets"', 'classPrefix="Plain"', $xml));
        self::assertFalse($mapping->mapper->getResultMap('Asset')->hasDiscriminator());
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $preview = new Preview();
        $preview->id = 3;
        $preview->title = 'invalid';
        $mapper = PlainRegistry::create($this->clients, new SessionContext());
        try {
            $mapper->updateGraph(new Gallery(10, [$preview]));
            self::fail('A type outside this relation cannot use the base update.');
        } catch (\UnexpectedValueException $exception) {
            self::assertStringContainsString('assets', $exception->getMessage());
        } finally {
            self::assertSame('three', $this->db->select('SELECT title FROM assets WHERE id = 3')[0]['title']);
        }
    }

    private static function batchXml(): string
    {
        return str_replace(
            ['\GraphInheritance\Repository"', 'orphanRemoval="true"', '</mapper>'],
            ['\GraphInheritance\BatchRepository"', 'orphanRemoval="true" insertBatch="addAssets"',
             '<insert id="addAssets">INSERT INTO assets (id, kind, title) VALUES
                <foreach collection="items" item="asset" separator=",">
                  (#{asset.id}, #{asset.kind}, #{asset.title})
                </foreach>
              </insert></mapper>'],
            self::XML
        );
    }

    public function testInsertBatchRejectsAnUnlistedSubtype(): void
    {
        $xml = str_replace(
            ['classPrefix="Assets"', '<case value="preview" resultMap="Preview"/>'],
            ['classPrefix="BatchAssets"', ''],
            self::batchXml()
        );
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $preview = new Preview();
        $preview->id = 4;
        $preview->title = 'invalid';
        $mapper = BatchAssetsRegistry::create($this->clients, new SessionContext());
        try {
            $mapper->insertGraph(new Gallery(10, [$preview]));
            self::fail('An unlisted subtype cannot be inserted by the relation.');
        } catch (\UnexpectedValueException $exception) {
            self::assertStringContainsString('assets', $exception->getMessage());
        } finally {
            self::assertSame([], $this->db->select('SELECT id FROM assets WHERE id = 4'));
        }
    }

    public function testInsertBatchChecksTheIdStrategyOfEveryDiscriminatorCase(): void
    {
        $xml = str_replace('id="Preview"', 'id="Preview" idStrategy="generated"', self::batchXml());
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('insertBatch');
        (new MappingCompiler())->validateXml($xml);
    }

    public function testUnknownDiscriminatorChildReportsAMappingErrorDuringParsing(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Missing');
        (new MappingCompiler())->validateXml(str_replace('resultMap="Preview"', 'resultMap="Missing"', self::XML));
    }

    public function testOwnedCycleThroughADiscriminatorCaseIsRejected(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Cyclic owned relation');
        (new MappingCompiler())->validateXml(str_replace(
            '<result property="caption" column="caption"/>',
            '<result property="caption" column="caption"/>
             <association property="gallery" resultMap="Gallery" ownership="owned" columnPrefix="parent_"/>',
            str_replace(' lookup="primaryKey"', '', self::XML)
        ));
    }

    public function testOwnedChildInsertUsesItsConcreteMap(): void
    {
        $image = clone $this->mapper->find(1);
        $image->id = 4;
        $this->mapper->insertGraph(new Gallery(10, [$image]));
        self::assertSame('first', $this->db->select('SELECT caption FROM assets WHERE id = 4')[0]['caption']);
    }

    public function testOwnedChildUpdateUsesItsConcreteMap(): void
    {
        $image = $this->mapper->find(1);
        $image->caption = 'updated';
        $this->mapper->updateGraph(new Gallery(10, [$image]));
        self::assertSame('updated', $this->db->select('SELECT caption FROM assets WHERE id = 1')[0]['caption']);
        self::assertSame('updated', $this->registry->getSnapshotMap()->get(Asset::class, '1')['caption']);
    }

    public function testCascadeThroughAnIntermediateMapWithoutOwnUpdate(): void
    {
        $targets = $this->mapper::OWNED_UPDATES[Exhibition::class];
        self::assertContains(Asset::class, $targets);
        self::assertContains(Illustration::class, $targets);
        self::assertNotContains(Preview::class, $targets);
        $asset = $this->mapper->find(2);
        $asset->title = 'nested';
        $this->mapper->updateGraph(new Exhibition(20, new Gallery(10, [$asset])));
        self::assertSame('nested', $this->db->select('SELECT title FROM assets WHERE id = 2')[0]['title']);
    }

    public function testOwnedChildDeleteUsesItsConcreteMap(): void
    {
        $this->mapper->deleteGraph(new Gallery(10, [$this->mapper->find(1)]));
        self::assertSame([], $this->db->select('SELECT id FROM assets WHERE id = 1'));
    }

    public function testOrphanRemovalUsesTheChildsConcreteMap(): void
    {
        $work = new UnitOfWork($this->registry, $this->db->getTransactionManager());
        $work->removeOrphans(new Gallery(10, []), 'assets', [$this->mapper->find(1)]);
        $work->flush();
        self::assertSame([], $this->db->select('SELECT id FROM assets WHERE id = 1'));
    }

    public function testCascadeCannotWriteAReadOnlySubtypeUsingBaseSql(): void
    {
        $preview = $this->mapper->find(3);
        $preview->title = 'must not change';
        try {
            $this->mapper->updateGraph(new Gallery(10, [$preview]));
            self::fail('A read-only subtype has no UPDATE.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Unsupported entity for updateGraph', $error->getMessage());
        }
        self::assertSame('three', $this->db->select('SELECT title FROM assets WHERE id = 3')[0]['title']);
    }

    public static function writes(): iterable
    {
        foreach (['insertGraph', 'updateGraph', 'deleteGraph'] as $method) {
            yield $method => [$method];
        }
    }

    /** @dataProvider writes */
    public function testReadOnlySubtypeCannotUseItsParentsWrites(string $method): void
    {
        $preview = $this->mapper->find(3);
        $preview->title = 'ignored';
        if ($method === 'insertGraph') {
            $preview = clone $preview;
            $preview->id = 4;
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsupported entity for ' . $method);
        $this->mapper->{$method}($preview);
    }
}
