<?php
declare(strict_types=1);

namespace Test\Integration\OrphanDispatch;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class Album
{
    public array $items = [];
    public function __construct(public int $id) {}
}

final class Playlist
{
    public array $items = [];
    public function __construct(public int $id) {}
}

final class Photo
{
    public function __construct(public int $id) {}
}

final class Track
{
    public function __construct(public int $id) {}
}

interface Repository
{
    public function removePhoto(int $id): void;
    public function removeTrack(int $id): void;
    public function removePhotos(array $items): void;
    public function removeTracks(array $items): void;
    public function clearAlbum(int $id): void;
    public function clearPlaylist(int $id): void;
}

/** @requires extension pdo_sqlite */
final class CodegenOrphanDispatchTest extends TestCase
{
    private const string XML = <<<'XML'
        <mapper namespace="Test\Integration\OrphanDispatch" classPrefix="Library" interface="Test\Integration\OrphanDispatch\Repository">
          <resultMap id="Photo" type="Test\Integration\OrphanDispatch\Photo" delete="removePhoto">
            <id property="id" column="id"/>
          </resultMap>
          <resultMap id="Track" type="Test\Integration\OrphanDispatch\Track" delete="removeTrack">
            <id property="id" column="id"/>
          </resultMap>
          <resultMap id="Album" type="Test\Integration\OrphanDispatch\Album">
            <id property="id" column="id"/>
            <collection property="items" resultMap="Photo" columnPrefix="photo_" ownership="owned"
                        orphanRemoval="true" deleteBatch="removePhotos" orphanRemovalByOwner="clearAlbum"/>
          </resultMap>
          <resultMap id="Playlist" type="Test\Integration\OrphanDispatch\Playlist">
            <id property="id" column="id"/>
            <collection property="items" resultMap="Track" columnPrefix="track_" ownership="owned"
                        orphanRemoval="true" deleteBatch="removeTracks" orphanRemovalByOwner="clearPlaylist"/>
          </resultMap>
          <delete id="removePhoto">DELETE FROM photos WHERE id = #{id}</delete>
          <delete id="removeTrack">DELETE FROM tracks WHERE id = #{id}</delete>
          <delete id="removePhotos">
            DELETE FROM photos WHERE id IN <foreach collection="items" item="item" open="(" close=")" separator=",">#{item.id}</foreach>
          </delete>
          <delete id="removeTracks">
            DELETE FROM tracks WHERE id IN <foreach collection="items" item="item" open="(" close=")" separator=",">#{item.id}</foreach>
          </delete>
          <delete id="clearAlbum">DELETE FROM photos WHERE album_id = #{id}</delete>
          <delete id="clearPlaylist">DELETE FROM tracks WHERE playlist_id = #{id}</delete>
        </mapper>
        XML;

    private PdoClient $db;

    protected function setUp(): void
    {
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->db->update('CREATE TABLE photos (id INTEGER PRIMARY KEY, album_id INTEGER)');
        $this->db->update('CREATE TABLE tracks (id INTEGER PRIMARY KEY, playlist_id INTEGER)');
        $this->db->insert('INSERT INTO photos VALUES (7, 1), (8, 2)');
        $this->db->insert('INSERT INTO tracks VALUES (7, 1), (8, 2)');
    }

    private function work(string $xml = self::XML): UnitOfWork
    {
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $factory = __NAMESPACE__ . '\\' . $mapping->mapper->getClassPrefix() . 'Registry';
        $context = new SessionContext();
        $mapper = $factory::create($clients, $context);
        $registry = new MapperRegistry([Playlist::class => $mapper, Album::class => $mapper], $context);
        return new UnitOfWork($registry, $this->db->getTransactionManager());
    }

    public function testSameRelationNameOnDifferentOwnersUsesTheRightDeleteBatch(): void
    {
        $work = $this->work();
        $work->removeOrphans(new Playlist(1), 'items', [new Track(7)]);
        $work->flush();
        $this->assertOnlyTrackWasRemoved();
    }

    public function testOwnerDeletionDispatchesByClassAndRelation(): void
    {
        $work = $this->work();
        $work->removeOrphansByOwner(new Playlist(1), 'items');
        $work->flush();
        $this->assertOnlyTrackWasRemoved();
    }

    public function testBatchDoesNotRequireAnIndividualChildDeleteStatement(): void
    {
        $work = $this->work(str_replace(['Library', ' delete="removeTrack"'], ['OnlyBatch', ''], self::XML));
        $work->removeOrphans(new Playlist(1), 'items', [new Track(7)]);
        $work->flush();
        $this->assertOnlyTrackWasRemoved();
    }

    public function testAnOrphanOnlyMapperExposesTheWriteGraphContract(): void
    {
        $work = $this->work(str_replace(['Library', ' delete="removePhoto"', ' delete="removeTrack"'], ['OnlyOrphans', '', ''], self::XML));
        $work->removeOrphans(new Playlist(1), 'items', [new Track(7)]);
        $work->flush();
        $this->assertOnlyTrackWasRemoved();
    }

    public function testBatchRejectsAChildOfTheWrongTypeBeforeDeletingAnything(): void
    {
        $work = $this->work();
        $work->removeOrphans(new Album(1), 'items', [new Track(7)]);
        try {
            $work->flush();
            self::fail('A track cannot be deleted as an album photo.');
        } catch (\UnexpectedValueException $error) {
            self::assertStringContainsString('items', $error->getMessage());
        }
        self::assertSame([7, 8], array_column($this->db->select('SELECT id FROM photos ORDER BY id'), 'id'));
        self::assertSame([7, 8], array_column($this->db->select('SELECT id FROM tracks ORDER BY id'), 'id'));
    }

    private function assertOnlyTrackWasRemoved(): void
    {
        self::assertSame([7, 8], array_column($this->db->select('SELECT id FROM photos ORDER BY id'), 'id'));
        self::assertSame([8], array_column($this->db->select('SELECT id FROM tracks ORDER BY id'), 'id'));
    }
}
