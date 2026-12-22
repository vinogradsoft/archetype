<?php
declare(strict_types=1);

namespace Test\Integration\WriteOrder;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Planning\CascadeGuard;
use Archetype\Codegen\Planning\LinkAction;
use Archetype\Codegen\Planning\SnapshotAction;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class Header
{
    public int $id = 21;
    public string $label = 'header';
}

final class Note
{
    public int $id = 31;
    public ?int $boardId { get => $this->board->id; }
    public string $text = 'note';

    public function __construct(public Board $board) {}
}

final class Attachment
{
    public int $id = 41;
}

final class Tag
{
    public int $id = 51;
}

final class Board
{
    public ?int $id = null;
    public string $title = 'board';
    public Header $header;
    public int $headerId { get => $this->header->id; }
    public array $notes;
    public array $tags;
    public array $files;

    public function __construct()
    {
        $this->header = new Header();
        $this->notes = [new Note($this)];
        $this->tags = [new Tag()];
    }
}

interface Repository
{
    public function addHeader(Header $header): void;
    public function editHeader(Header $header): void;
    public function removeHeader(int $id): void;
    public function addNote(Note $note): void;
    public function editNote(Note $note): void;
    public function removeNote(int $id): void;
    public function addBoard(Board $board): int;
    public function editBoard(Board $board, array $fields): void;
    public function removeBoard(int $id): void;
    public function addTag(Board $board, Tag $tag): void;
    public function removeTags(Board $board): void;
    public function detachFiles(Board $board): void;
}

/** @requires extension pdo_sqlite */
final class CodegenWriteGraphSequenceTest extends TestCase
{
    private const string XML = <<<'XML'
        <mapper namespace="Test\Integration\WriteOrder" classPrefix="Boards" interface="Test\Integration\WriteOrder\Repository">
          <resultMap id="Header" type="Test\Integration\WriteOrder\Header" insert="addHeader" update="editHeader" delete="removeHeader">
            <id property="id" column="id"/>
            <result property="label" column="label"/>
          </resultMap>
          <resultMap id="Note" type="Test\Integration\WriteOrder\Note" insert="addNote" update="editNote" delete="removeNote">
            <id property="id" column="id"/>
            <result property="text" column="text"/>
          </resultMap>
          <resultMap id="File" type="Test\Integration\WriteOrder\Attachment">
            <id property="id" column="id"/>
          </resultMap>
          <resultMap id="Tag" type="Test\Integration\WriteOrder\Tag">
            <id property="id" column="id"/>
          </resultMap>
          <resultMap id="Board" type="Test\Integration\WriteOrder\Board" insert="addBoard" update="editBoard" delete="removeBoard"
                     idStrategy="generated" persistMissingId="insert">
            <id property="id" column="id"/>
            <result property="title" column="title"/>
            <association property="header" resultMap="Header" ownership="owned" columnPrefix="h_" insertOrder="before"/>
            <collection property="notes" resultMap="Note" ownership="owned" columnPrefix="n_"/>
            <collection property="files" resultMap="File" ownership="owned" columnPrefix="f_" deleteMode="detach" detach="detachFiles"/>
            <collection property="tags" resultMap="Tag" ownership="link" columnPrefix="t_" link="addTag" unlinkByOwner="removeTags"/>
          </resultMap>
          <insert id="addHeader">INSERT INTO headers VALUES (#{header.id}, #{header.label})</insert>
          <update id="editHeader">UPDATE headers SET label = #{header.label} WHERE id = #{header.id}</update>
          <delete id="removeHeader">DELETE FROM headers WHERE id = #{id}</delete>
          <insert id="addNote">INSERT INTO notes VALUES (#{note.id}, #{note.boardId}, #{note.text})</insert>
          <update id="editNote">UPDATE notes SET text = #{note.text} WHERE id = #{note.id}</update>
          <delete id="removeNote">DELETE FROM notes WHERE id = #{id}</delete>
          <insert id="addBoard">INSERT INTO boards (header_id, title) VALUES (#{board.headerId}, #{board.title})</insert>
          <update id="editBoard">
            UPDATE boards <set><if test="fields.title">title = #{board.title}</if></set> WHERE id = #{board.id}
          </update>
          <delete id="removeBoard">DELETE FROM boards WHERE id = #{id}</delete>
          <insert id="addTag">INSERT INTO tags VALUES (#{board.id}, #{tag.id})</insert>
          <delete id="removeTags">DELETE FROM tags WHERE board_id = #{board.id}</delete>
          <update id="detachFiles">UPDATE files SET board_id = NULL WHERE board_id = #{board.id}</update>
        </mapper>
        XML;

    private PdoClient $db;
    private SessionContext $session;
    private BoardsMapper $mapper;
    private array $sql = [];

    public static function setUpBeforeClass(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    protected function setUp(): void
    {
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->db->update('PRAGMA foreign_keys = ON');
        $this->db->update('CREATE TABLE headers (id INTEGER PRIMARY KEY, label TEXT)');
        $this->db->update('CREATE TABLE boards (id INTEGER PRIMARY KEY, header_id INT REFERENCES headers, title TEXT)');
        $this->db->update('CREATE TABLE notes (id INTEGER PRIMARY KEY, board_id INT NOT NULL REFERENCES boards, text TEXT)');
        $this->db->update('CREATE TABLE tags (board_id INT NOT NULL REFERENCES boards, tag_id INT, PRIMARY KEY (board_id, tag_id))');
        $this->db->update('CREATE TABLE files (id INTEGER PRIMARY KEY, board_id INT REFERENCES boards)');
        $this->db->setLogger(function (string $kind, string $sql): void {
            if (preg_match('/^\s*(?:INSERT INTO|UPDATE|DELETE FROM)\s+(\w+)/i', $sql, $match)) {
                $this->sql[] = $kind . ' ' . $match[1];
            }
        });
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $this->session = new SessionContext();
        $this->mapper = BoardsRegistry::create($clients, $this->session);
    }

    public function testCascadeGuardsSeparateGroupsThatCanChangeTheOwnerId(): void
    {
        $plans = (new MappingCompiler())->compileXml(self::XML)->writes->operations;
        $write = $plans['Board'];
        self::assertSame('updateBoardGraph', $write->fullUpdateMethod);
        self::assertSame('updateBoardGraphFields', $write->partialUpdateMethod);
        self::assertSame('updateHeaderSelf', $plans['Header']->fullUpdateMethod);
        self::assertSame('updateHeaderFields', $plans['Header']->partialUpdateMethod);
        self::assertNull($plans['Tag']->fullUpdateMethod);
        self::assertNull($plans['Tag']->partialUpdateMethod);
        $steps = $write->relations;
        self::assertSame(['header'], array_map(static fn($step) => $step->relation->getProperty(), $steps->insertBefore));
        self::assertSame(['notes', 'tags'], array_map(static fn($step) => $step->relation->getProperty(), $steps->insertAfter));
        self::assertSame(SnapshotAction::REPLACE, $write->insert->snapshot);
        self::assertSame(SnapshotAction::MERGE, $write->update->partialSnapshot);
        self::assertSame(SnapshotAction::EVICT, $write->delete->snapshot);

        self::assertSame([
            CascadeGuard::RequireFullUpdateFields, CascadeGuard::ReadOwnerKey,
            LinkAction::ReadAndValidate, CascadeGuard::CheckOwnerKey,
            'header', CascadeGuard::CheckOwnerKey,
        ], array_map(static fn($step) => $step instanceof CascadeGuard ? $step : ($step->action ?? $step->relation->getProperty()), $steps->updateBefore));
        self::assertSame([
            'notes', CascadeGuard::CheckOwnerKey, LinkAction::UnlinkByOwner,
            CascadeGuard::CheckOwnerKey, LinkAction::Link,
        ], array_map(static fn($step) => $step instanceof CascadeGuard ? $step : ($step->action ?? $step->relation->getProperty()), $steps->updateAfter));
        [$notes, $one, $tags, $two, $files, $three] = $steps->deleteBefore;
        self::assertSame(['notes', 'tags', 'files'], array_map(
            static fn($step) => $step->relation->getProperty(), [$notes, $tags, $files],
        ));
        self::assertSame(array_fill(0, 3, CascadeGuard::CheckOwnerKey), [$one, $two, $three]);
        self::assertSame(SnapshotAction::NONE, $tags->snapshot);
        self::assertSame(SnapshotAction::EVICT_TYPE, $files->snapshot);
        self::assertSame('header', $steps->deleteAfter[0]->relation->getProperty());
    }

    public function testGeneratedOwnerKeyAndOrderForAllThreeOperations(): void
    {
        $board = new Board();
        $this->mapper->insertGraph($board);
        self::assertSame(['insert headers', 'insert boards', 'insert notes', 'insert tags'], $this->sql);
        self::assertSame(1, $board->id);
        self::assertSame(1, $this->db->select('SELECT board_id FROM notes')[0]['board_id']);
        self::assertSame($board, $this->session->identityMap->get(Board::class, '1'));
        self::assertSame(['title' => 'board'], $this->session->snapshotMap->get(Board::class, '1'));

        $this->sql = [];
        self::assertSame([], $this->mapper->updateGraph($board, ['other' => true]));
        self::assertSame([], $this->sql);
        $board->title = 'edited';
        $board->tags[0]->id = 52;
        self::assertSame(['title' => true], $this->mapper->updateGraph($board, ['title' => true]));
        self::assertSame(['update headers', 'update boards', 'update notes', 'delete tags', 'insert tags'], $this->sql);
        self::assertSame(['title' => 'edited'], $this->session->snapshotMap->get(Board::class, '1'));
        self::assertSame([['board_id' => 1, 'tag_id' => 52]], $this->db->select('SELECT * FROM tags'));
        $this->sql = [];
        self::assertNull($this->mapper->updateGraph($board));
        self::assertSame(['update headers', 'update boards', 'update notes', 'delete tags', 'insert tags'], $this->sql);

        $this->db->insert('INSERT INTO files VALUES (41, 1)');
        $this->session->identityMap->put(Attachment::class, '41', new Attachment());
        $this->session->snapshotMap->put(Attachment::class, '41', ['id' => 41]);
        $this->sql = [];
        $this->mapper->deleteGraph($board);
        self::assertSame(['delete notes', 'delete tags', 'update files', 'delete boards', 'delete headers'], $this->sql);
        self::assertSame([['id' => 41, 'board_id' => null]], $this->db->select('SELECT * FROM files'));
        self::assertSame([], $this->session->identityMap->getAll());
        foreach ([Board::class => '1', Header::class => '21', Note::class => '31', Attachment::class => '41'] as $type => $key) {
            self::assertNull($this->session->snapshotMap->get($type, $key));
        }
    }

    public function testRollbackAfterLinkFailureRestoresGeneratedKeyAndAllSnapshots(): void
    {
        $board = new Board();
        $board->tags[] = new Tag();
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        try {
            $this->mapper->insertGraph($board);
            self::fail('Duplicate link');
        } catch (\PDOException $failure) {
            self::assertStringContainsString('UNIQUE', $failure->getMessage());
        }
        self::assertSame(1, $board->id);
        self::assertSame(['insert headers', 'insert boards', 'insert notes', 'insert tags', 'insert tags'], $this->sql);
        self::assertSame($board, $this->session->identityMap->get(Board::class, '1'));
        $tx->rollBack();
        self::assertNull($board->id);
        self::assertSame([], $this->session->identityMap->getAll());
        foreach ([Board::class => '1', Header::class => '21', Note::class => '31', Attachment::class => '41'] as $type => $key) {
            self::assertNull($this->session->snapshotMap->get($type, $key));
        }
        self::assertSame([], $this->db->select('SELECT * FROM headers'));
    }

    public function testDispatchPreservesUnknownTypeAndMissingOperationContracts(): void
    {
        $unknown = new \stdClass();
        self::assertNull($this->mapper->extractId($unknown));
        self::assertSame('error', $this->mapper->persistMissingIdPolicy($unknown));
        self::assertFalse($this->mapper->supportsFieldUpdate($unknown));
        self::assertNull($this->mapper->updateFieldsAllowlist($unknown));
        self::assertTrue($this->mapper->supportsFieldUpdate(new Board()));
        self::assertSame(['title' => true], $this->mapper->updateFieldsAllowlist(new Board()));
        self::assertFalse($this->mapper->supportsFieldUpdate(new Header()));
        self::assertSame(['label' => true], $this->mapper->updateFieldsAllowlist(new Header()));
        self::assertNull($this->mapper->updateFieldsAllowlist(new Tag()));
        foreach (['insertGraph', 'updateGraph', 'deleteGraph', 'identityType', 'snapshotEntity'] as $method) {
            try {
                $this->mapper->{$method}($unknown);
                self::fail('Unsupported class');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('Unsupported entity', $error->getMessage());
            }
        }
        self::assertSame([], $this->sql);
    }
}
