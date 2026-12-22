<?php
declare(strict_types=1);

namespace Test\Integration\LinkReplacement;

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

final class Folder
{
    public int $id;
    public string $title;
    public iterable $tags;
    public ?Tag $featured;
}

class Tag
{
    public function __construct(public int $id) {}

    public function number(): int
    {
        return $this->id;
    }
}

final class Note
{
    public int $id;
    public string $text;
}

interface SingleLinkRepository
{
    public function getFolder(int $id): Folder;
    public function featured(int $folderId): Tag;
    public function unlink(int $id): void;
    public function link(Folder $folder, Tag $tag): void;
}

interface Repository
{
    public function getNote(int $id): Note;
    public function saveNote(Note $note): void;
    public function getFolder(int $id): Folder;
    public function tags(int $folderId): array;
    public function rename(Folder $folder, array $fields): void;
    public function unlink(Folder $folder): void;
    public function link(Folder $folder, Tag $tag): void;
}

/** @requires extension pdo_sqlite */
final class CodegenLinkReplacementTest extends TestCase
{
    private PdoClient $db;
    private FolderMapper $mapper;
    private UnitOfWork $work;

    public static function setUpBeforeClass(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration\LinkReplacement" classPrefix="Folder" interface="Test\Integration\LinkReplacement\Repository">
              <resultMap id="Tag" type="Test\Integration\LinkReplacement\Tag">
                <id property="id" column="id"/>
              </resultMap>
              <resultMap id="Folder" type="Test\Integration\LinkReplacement\Folder" update="rename">
                <id property="id" column="id"/>
                <result property="title" column="title"/>
                <collection property="tags" select="tags" column="id" lazy="true" collectionClass="ArrayObject"
                            ownership="link" link="link" unlinkByOwner="unlink"/>
              </resultMap>
              <resultMap id="Note" type="Test\Integration\LinkReplacement\Note" update="saveNote">
                <id property="id" column="id"/>
                <result property="text" column="text"/>
              </resultMap>
              <select id="getNote" resultMap="Note" lookup="primaryKey">SELECT id, text FROM notes WHERE id = #{id}</select>
              <update id="saveNote">UPDATE notes SET text = #{note.text} WHERE id = #{note.id}</update>
              <select id="getFolder" resultMap="Folder">SELECT id, title FROM folders WHERE id = #{id}</select>
              <select id="tags" resultMap="Tag">SELECT tag_id AS id FROM links WHERE folder_id = #{folderId} ORDER BY tag_id</select>
              <update id="rename">UPDATE folders <set><if test="fields.title">title = #{folder.title},</if></set> WHERE id = #{folder.id}</update>
              <delete id="unlink">DELETE FROM links WHERE folder_id = #{folder.id}</delete>
              <insert id="link">INSERT INTO links (folder_id, tag_id) VALUES (#{folder.id}, #{tag.id})</insert>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    protected function setUp(): void
    {
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->db->update('CREATE TABLE folders (id INTEGER PRIMARY KEY, title TEXT)');
        $this->db->update('CREATE TABLE links (folder_id INTEGER, tag_id INTEGER, PRIMARY KEY (folder_id, tag_id))');
        $this->db->insert("INSERT INTO folders VALUES (1, 'one'), (2, 'two')");
        $this->db->insert('INSERT INTO links VALUES (1, 41), (1, 42), (2, 51)');
        $this->db->update('CREATE TABLE notes (id INTEGER PRIMARY KEY, text TEXT)');
        $this->db->insert("INSERT INTO notes VALUES (2, 'note')");
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $mapper = FolderRegistry::create($clients, new SessionContext());
        $registry = new MapperRegistry([Folder::class => $mapper, Note::class => $mapper], $mapper->sessionContext());
        $this->mapper = $registry->getMapper(Folder::class);
        $this->work = new UnitOfWork($registry, $this->db->getTransactionManager());
    }

    private function ids(int $folder = 1): array
    {
        return array_column($this->db->select("SELECT tag_id FROM links WHERE folder_id = $folder ORDER BY tag_id"), 'tag_id');
    }

    public function testSingleLazyLinkLoadsItsKeyBeforeUnlinkingByTheOwnersScalarId(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration\LinkReplacement" classPrefix="SingleLink"
                    interface="Test\Integration\LinkReplacement\SingleLinkRepository">
              <resultMap id="Tag" type="Test\Integration\LinkReplacement\Tag">
                <id property="id" column="id"/>
              </resultMap>
              <resultMap id="Folder" type="Test\Integration\LinkReplacement\Folder">
                <id property="id" column="id"/>
                <association property="featured" select="featured" column="id" lazy="true"
                             ownership="link" link="link" unlinkByOwner="unlink"/>
              </resultMap>
              <select id="getFolder" resultMap="Folder">SELECT id FROM folders WHERE id = #{id}</select>
              <select id="featured" resultMap="Tag">SELECT tag_id AS id FROM links WHERE folder_id = #{folderId}</select>
              <delete id="unlink">DELETE FROM links WHERE folder_id = #{id}</delete>
              <insert id="link">INSERT INTO links VALUES (#{folder.id}, #{tag.id})</insert>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $mapper = SingleLinkRegistry::create($clients, new SessionContext());
        $folder = $mapper->getFolder(2);
        self::assertInstanceOf(FeaturedLazy::class, $folder->featured);
        self::assertFalse(isset($folder->featured->id));
        $unlinked = [];
        $this->db->setLogger(static function (string $kind, string $sql, ?array $args) use (&$unlinked): void {
            if ($kind === 'delete') {
                $unlinked[] = $args;
            }
        });
        $mapper->updateGraph($folder);
        self::assertSame([51], $this->ids(2));
        self::assertSame(51, $folder->featured->number());
        $folder->featured = null;
        $mapper->updateGraph($folder);
        self::assertSame([], $this->ids(2));
        self::assertSame([41, 42], $this->ids(1));
        self::assertSame([['id' => 2], ['id' => 2]], $unlinked);
    }

    public function testDirtyCheckingPreservesAnUnopenedLazyCollection(): void
    {
        $folder = $this->mapper->getFolder(1);
        $folder->title = 'renamed';
        $this->work->flush();
        self::assertSame('renamed', $this->db->select('SELECT title FROM folders WHERE id = 1')[0]['title']);
        self::assertSame([41, 42], $this->ids());
        self::assertSame([51], $this->ids(2));
    }

    public function testGeneratorReadsTheOriginalLinksOnceEvenWithRepeatedIteratorKeys(): void
    {
        $folder = $this->mapper->getFolder(1);
        $folder->tags = (function (): iterable {
            foreach ($this->ids() as $id) {
                yield 0 => new Tag($id);
            }
            yield 0 => new Tag(43);
        })();
        $this->mapper->updateGraph($folder);
        self::assertSame([41, 42, 43], $this->ids());
    }

    public function testThrowingIteratorCannotDeleteLinksInAutocommitMode(): void
    {
        $folder = $this->mapper->getFolder(1);
        $folder->tags = (static function (): iterable {
            yield new Tag(61);
            throw new \DomainException('link source unavailable');
        })();
        try {
            $this->mapper->updateGraph($folder);
            self::fail('Expected the iterator to fail.');
        } catch (\DomainException $error) {
            self::assertSame('link source unavailable', $error->getMessage());
        }
        self::assertSame([41, 42], $this->ids());
    }

    public function testIteratorCannotRedirectTheReplacementToAnotherOwner(): void
    {
        $folder = $this->mapper->getFolder(1);
        $folder->tags = (static function () use ($folder): iterable {
            $folder->id = 2;
            yield new Tag(17);
        })();
        try {
            $this->mapper->updateGraph($folder);
            self::fail('Changing the owner must stop the write.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        }
        self::assertSame([41, 42], $this->ids());
        self::assertSame([51], $this->ids(2));
    }

    public function testUninitializedCollectionCannotClearExistingLinks(): void
    {
        $folder = new Folder();
        $folder->id = 1;
        $folder->title = 'new title';
        try {
            $this->mapper->updateGraph($folder);
            self::fail('Use an explicit empty collection to clear all links.');
        } catch (\UnexpectedValueException $error) {
            self::assertStringContainsString('tags', $error->getMessage());
        }
        self::assertSame([41, 42], $this->ids());
        self::assertSame('one', $this->db->select('SELECT title FROM folders WHERE id = 1')[0]['title']);
    }

    public function testInvalidElementCannotDeleteExistingLinks(): void
    {
        $folder = $this->mapper->getFolder(1);
        $folder->tags = [new Tag(17), new \stdClass()];
        try {
            $this->mapper->updateGraph($folder);
            self::fail('A link needs the mapped target class.');
        } catch (\UnexpectedValueException $error) {
            self::assertStringContainsString('tags', $error->getMessage());
        }
        self::assertSame([41, 42], $this->ids());
    }

    public function testAMissingChildIdCannotClearTheOriginalRows(): void
    {
        $folder = $this->mapper->getFolder(1);
        $tag = new Tag(19);
        unset($tag->id);
        $folder->tags = [new Tag(18), $tag];
        try {
            $this->mapper->updateGraph($folder);
            self::fail('All targets must have a key before unlinking.');
        } catch (\UnexpectedValueException $error) {
            self::assertStringContainsString('tags', $error->getMessage());
        } finally {
            self::assertSame([41, 42], $this->ids());
        }
    }

    public function testAChangedManagedChildIdCannotRedirectALink(): void
    {
        $folder = $this->mapper->getFolder(1);
        $first = $this->mapper->tags(1)[0];
        $first->id = 51;
        $folder->tags = [$first];
        try {
            $this->mapper->updateGraph($folder);
            self::fail('A managed tag cannot be linked using another tag ID.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        } finally {
            self::assertSame([41, 42], $this->ids());
        }
    }

    public function testReplacingLinksDoesNotDiscardUnrelatedPendingEdits(): void
    {
        $folder = $this->mapper->getFolder(1);
        $other = $this->mapper->getNote(2);
        $other->text = 'pending';
        $folder->tags = [new Tag(19)];
        $this->mapper->updateGraph($folder);
        self::assertSame($other, $this->mapper->getNote(2));
        $this->work->flush();
        self::assertSame('pending', $this->db->select('SELECT text FROM notes WHERE id = 2')[0]['text']);
        self::assertSame([19], $this->ids());
        self::assertSame([51], $this->ids(2));
    }

    public function testUnlinkObserverCannotRedirectInsertsToAnotherFolder(): void
    {
        $folder = $this->mapper->getFolder(1);
        $folder->title = 'modified';
        $folder->tags = [new Tag(19)];
        $this->db->setLogger(function () use ($folder): void {
            $this->db->setLogger(function () use ($folder): void {
                $this->db->setLogger(null);
                $folder->id = 2;
            });
        });
        try {
            $this->work->flush();
            self::fail('The owner changed during unlink.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        } finally {
            $this->db->setLogger(null);
            self::assertSame([41, 42], $this->ids());
            self::assertSame([51], $this->ids(2));
        }
    }

    public function testFinalIteratorStepCannotRedirectAYieldedTag(): void
    {
        $folder = $this->mapper->getFolder(1);
        $folder->tags = (static function (): iterable {
            $first = new Tag(19);
            yield $first;
            $first->id = 51;
        })();

        try {
            $this->mapper->updateGraph($folder);
            self::fail('All yielded IDs must still match before replacing links.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        } finally {
            self::assertSame([41, 42], $this->ids());
        }
    }

    public function testObserverCannotRedirectAQueuedTagAfterReplacementStarts(): void
    {
        $folder = $this->mapper->getFolder(1);
        $folder->title = 'changed';
        $tag = new Tag(19);
        $folder->tags = [$tag];
        $this->db->setLogger(function () use ($tag): void {
            $this->db->setLogger(null);
            $tag->id = 51;
        });
        try {
            $this->work->flush();
            self::fail('A tag ID changed after collection validation.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        } finally {
            $this->db->setLogger(null);
            self::assertSame([41, 42], $this->ids());
            self::assertSame('one', $this->db->select('SELECT title FROM folders WHERE id = 1')[0]['title']);
        }
    }

    public function testEmptyEffectiveFieldMaskDoesNotReplaceLinks(): void
    {
        $folder = $this->mapper->getFolder(1);
        $folder->tags = [];
        self::assertSame([], $this->mapper->updateGraph($folder, []));
        self::assertSame([41, 42], $this->ids());
        self::assertSame([], $this->mapper->updateGraph($folder, ['unmapped' => true]));
        self::assertSame([41, 42], $this->ids());
    }

    public function testAnExplicitEmptySetClearsOnlyTheOwnersLinks(): void
    {
        $folder = $this->mapper->getFolder(1);
        $folder->tags = [];
        $this->mapper->updateGraph($folder);
        self::assertSame([], $this->ids());
        self::assertSame([51], $this->ids(2));
    }
}
