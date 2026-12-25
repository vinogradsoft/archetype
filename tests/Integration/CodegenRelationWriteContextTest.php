<?php
declare(strict_types=1);

namespace Test\Integration\RelationContext;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Database\RetryPolicy;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\ManagedMapper;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\SinglePassCollection;
use Archetype\Mapper\UnitOfWork;
use Archetype\Util\ArrayList;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

class Item
{
    public string $kind = 'entry';

    public function __construct(public int $id, public int $tenant = 7, public int $actor = 99) {}
}

final class Cover extends Item {}

final class Stamp extends Item {}

final class Entry extends Item
{
    public ?Stamp $stamp = null;
    public iterable $stamps = [];
    public string $label = 'entry';
}

final class Badge extends Item
{
    public int $account = 7;
}

final class File extends Item {}

final class Book extends Item
{
    public string $label = 'book';
    public ?Cover $cover = null;
    public iterable $entries = [];
    public iterable $badges = [];
    public array $files = [];
}

final class Entries implements \IteratorAggregate
{
    public int $reads = 0;

    public function __construct(public \Traversable $source) {}

    public function getIterator(): \Traversable
    {
        ++$this->reads;
        return $this->source;
    }
}

interface Repository
{
    public function addCover(int $id, int $tenant, int $actor): void;
    public function addBook(int $id, string $label, int $tenant, int $actor): void;
    public function editBook(int $id, string $label, int $tenant, int $actor): void;
    public function dropBook(int $id, int $tenant): void;
    public function addEntry(int $id, string $label, int $tenant, int $actor): void;
    public function editEntry(int $id, string $label, int $tenant, int $actor): void;
    public function dropEntry(int $id, int $tenant): void;
    public function addStamp(int $id, int $tenant, int $actor): void;
    public function linkBadge(Book $book, Badge $badge, int $tenant, int $actor): void;
    public function clearBadges(Book $book, int $tenant): void;
    public function detachFile(Book $book, File $file, int $tenant, int $actor): void;
    public function clearEntries(Book $book, int $tenant): void;
}

interface Batch
{
    public function putBook(int $id, int $tenant): void;
    public function putEntries(array $items): void;
}

interface InvalidBatch
{
    public function putBook(int $id, int $tenant): void;
    public function putEntries(array $items, int $tenant): void;
}

interface PlainBooks
{
    public function addBook(int $id): void;
    public function addEntry(int $id, string $label): void;
}

interface Catalogue
{
    public function findEntry(int $id): Entry;
}

/** @group security */
final class CodegenRelationWriteContextTest extends TestCase
{
    private const string XML = <<<'XML'
        <mapper namespace="Test\Integration\RelationContext" classPrefix="Books" interface="Test\Integration\RelationContext\Repository"
                tenantColumn="org" tenantParam="tenant" auditUpdatedByColumn="author" auditActorParam="actor">
          <resultMap id="Book" type="Test\Integration\RelationContext\Book" insert="addBook" update="editBook" delete="dropBook">
            <id property="id" column="id"/>
            <result property="tenant" column="org"/>
            <result property="actor" column="author"/>
            <result property="label" column="label"/>
            <association property="cover" resultMap="Cover" columnPrefix="c_" ownership="owned" insertOrder="before"/>
            <collection property="entries" resultMap="Entry" columnPrefix="e_" ownership="owned" orphanRemoval="true"
                        orphanRemovalByOwner="clearEntries"/>
            <collection property="badges" resultMap="Badge" columnPrefix="b_" ownership="link" link="linkBadge"
                        unlinkByOwner="clearBadges"/>
            <collection property="files" resultMap="File" columnPrefix="f_" ownership="owned" deleteMode="detach" detach="detachFile"/>
          </resultMap>
          <resultMap id="Cover" type="Test\Integration\RelationContext\Cover" insert="addCover">
            <id property="id" column="id"/>
            <result property="tenant" column="org"/>
            <result property="actor" column="author"/>
          </resultMap>
          <resultMap id="Entry" type="Test\Integration\RelationContext\Entry" insert="addEntry" update="editEntry" delete="dropEntry">
            <id property="id" column="id"/>
            <result property="tenant" column="org"/>
            <result property="actor" column="author"/>
            <result property="label" column="label"/>
            <association property="stamp" resultMap="Stamp" columnPrefix="s_" ownership="owned"/>
          </resultMap>
          <resultMap id="Stamp" type="Test\Integration\RelationContext\Stamp" insert="addStamp">
            <id property="id" column="id"/>
            <result property="tenant" column="org"/>
            <result property="actor" column="author"/>
          </resultMap>
          <resultMap id="Badge" type="Test\Integration\RelationContext\Badge">
            <id property="id" column="id"/>
            <result property="tenant" column="org"/>
            <result property="actor" column="author"/>
          </resultMap>
          <resultMap id="File" type="Test\Integration\RelationContext\File">
            <id property="id" column="id"/>
            <result property="tenant" column="org"/>
            <result property="actor" column="author"/>
          </resultMap>
          <insert id="addCover">INSERT INTO covers (id) VALUES (#{id})</insert>
          <insert id="addBook">INSERT INTO books (id, label) VALUES (#{id}, #{label})</insert>
          <update id="editBook">UPDATE books SET label = #{label} WHERE id = #{id}</update>
          <delete id="dropBook">DELETE FROM books WHERE id = #{id}</delete>
          <insert id="addEntry">INSERT INTO entries (id, label, owner) VALUES (#{id}, #{label}, 1)</insert>
          <update id="editEntry">UPDATE entries SET label = #{label} WHERE id = #{id}</update>
          <delete id="dropEntry">DELETE FROM entries WHERE id = #{id}</delete>
          <insert id="addStamp">INSERT INTO stamps (id) VALUES (#{id})</insert>
          <insert id="linkBadge">INSERT INTO badges (owner, badge) VALUES (#{book.id}, #{badge.id})</insert>
          <delete id="clearBadges">DELETE FROM badges WHERE owner = #{book.id}</delete>
          <update id="detachFile">UPDATE files SET owner = NULL WHERE owner = #{book.id} AND id = #{file.id}</update>
          <delete id="clearEntries">DELETE FROM entries WHERE owner = #{book.id}</delete>
        </mapper>
        XML;

    private const string BATCH = <<<'XML'
        <mapper namespace="Test\Integration\RelationContext" classPrefix="Batch" interface="Test\Integration\RelationContext\Batch"
                tenantColumn="org" tenantParam="tenant">
          <resultMap id="Book" type="Test\Integration\RelationContext\Book" insert="putBook">
            <id property="id" column="id"/>
            <result property="tenant" column="org"/>
            <collection property="entries" resultMap="Entry" ownership="owned" columnPrefix="e_" batchChunk="2" insertBatch="putEntries"/>
          </resultMap>
          <resultMap id="Entry" type="Test\Integration\RelationContext\Entry">
            <id property="id" column="id"/>
            <result property="label" column="label"/>
          </resultMap>
          <insert id="putBook">INSERT INTO books (id) VALUES (#{id})</insert>
          <insert id="putEntries" applyTenantScope="false">
            INSERT INTO catalogue (id, label) VALUES
            <foreach collection="items" item="e" separator=",">(#{e.id}, #{e.label})</foreach>
          </insert>
        </mapper>
        XML;

    private PdoClient $db;
    private ClientRegistry $clients;
    private SessionContext $session;
    private UnitOfWork $work;
    private BooksMapper $mapper;
    private array $log = [];
    private ?\Closure $afterBookInsert = null;

    protected function setUp(): void
    {
        $this->db = new PdoClient(new SqliteAccess([]));
        foreach (['books', 'covers', 'entries', 'stamps', 'files'] as $table) {
            $this->db->update("CREATE TABLE {$table} (id INT, org INT, author INT, label TEXT, owner INT, PRIMARY KEY (org, id))");
        }
        $this->db->update('CREATE TABLE badges (owner INT, badge INT, org INT, author INT, PRIMARY KEY (org, owner, badge))');
        $this->db->insert('INSERT INTO files (id, owner, org) VALUES (90, 1, 7), (90, 1, 8)');
        $this->db->insert('INSERT INTO entries (id, owner, org) VALUES (3, 1, 8)');
        $this->clients = new ClientRegistry();
        $this->clients->register('default', fn() => $this->db);
        $this->session = new SessionContext(tenant: 7, actor: 10);
        $this->mapper = $this->writer(self::XML, $this->session);
        $this->work = $this->unitOfWork($this->mapper);
        $this->db->setLogger(function (string $kind, string $sql, ?array $params): void {
            if (preg_match('/^\s*(?:INSERT INTO|DELETE FROM|UPDATE) (\w+)/', $sql, $match)) {
                $this->log[] = [$kind . ' ' . $match[1], $params, $sql];
                $this->session->setActor(42);
                if ($kind === 'insert' && $match[1] === 'books') {
                    ($this->afterBookInsert)?->__invoke();
                }
            }
        });
    }

    private function writer(string $xml, SessionContext $session): ManagedMapper
    {
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        return ($mapping->symbols->registry)::create($this->clients, $session);
    }

    private function unitOfWork(ManagedMapper $mapper): UnitOfWork
    {
        $registry = new MapperRegistry([Book::class => $mapper, Entry::class => $mapper], $mapper->sessionContext());
        return new UnitOfWork($registry, $this->db->getTransactionManager());
    }

    private function book(): Book
    {
        $book = new Book(1);
        $book->cover = new Cover(2);
        $entry = new Entry(3);
        $entry->stamp = new Stamp(4);
        $book->entries = [$entry];
        $book->badges = [new Badge(5)];
        $book->files = [new File(90)];
        return $book;
    }

    public function testADeepMismatchAndALinkMismatchAreKnownBeforeTheFirstWrite(): void
    {
        $book = $this->book();
        $stamp = $book->entries[0]->stamp;
        $stamp->tenant = 8;
        $this->work->add($book);
        try {
            $this->work->flush(FlushOptions::withoutTransaction());
            self::fail('Tenant mismatch on a grandchild');
        } catch (\LogicException $error) {
            self::assertStringContainsString('tenant', $error->getMessage());
        }
        self::assertSame([], $this->log);
        self::assertSame(1, $this->work->pendingCount());
        $stamp->tenant = 7;
        $book->badges[0]->tenant = 8;
        try {
            $this->mapper->insertBookGraph($book);
            self::fail('Tenant mismatch on a link target');
        } catch (\LogicException $error) {
            self::assertStringContainsString('tenant', $error->getMessage());
        }
        self::assertSame([], $this->log);
        $book->badges[0]->tenant = 7;
        $this->session->setActor(15);
        $this->work->flush();
        self::assertSame(array_fill(0, 5, 10), array_column(array_column($this->log, 1), 'actor'));
    }

    public function testLinkUsesTheWriteMapOnlyForTheMatchingSide(): void
    {
        $xml = str_replace(
            ['classPrefix="Books"', '<insert id="linkBadge">'],
            [
                'classPrefix="BadgePolicy"',
                <<<'XML'
                <writeMap id="BadgeWrite" type="Test\Integration\RelationContext\Badge">
                  <field property="account" column="OrG"/>
                </writeMap>
                <insert id="linkBadge" writeMap="BadgeWrite">
                XML,
            ],
            self::XML,
        );
        try {
            (new MappingCompiler())->validateXml($xml);
            self::fail('The link target maps org to both tenant and account.');
        } catch (MappingException $error) {
            self::assertSame('BadgeWrite', $error->definitionId);
            self::assertSame('account', $error->definitionProperty);
            self::assertStringContainsString("resultMap 'Badge'", $error->description);
        }
        $xml = str_replace(
            <<<'XML'
              <resultMap id="Badge" type="Test\Integration\RelationContext\Badge">
                <id property="id" column="id"/>
                <result property="tenant" column="org"/>
            XML,
            <<<'XML'
              <resultMap id="Badge" type="Test\Integration\RelationContext\Badge">
                <id property="id" column="id"/>
                <result property="account" column="badge_org"/>
            XML,
            $xml,
        );
        $mapper = $this->writer($xml, $this->session);
        $work = $this->unitOfWork($mapper);
        $book = $this->book();
        $book->badges[0]->account = 8;
        $work->add($book);
        try {
            $work->flush();
            self::fail('The link target has a different tenant.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('tenant', $error->getMessage());
        }
        self::assertSame([], $this->log);
        self::assertSame([], $this->session->identityMap->getAll());
        $book->badges[0]->account = 7;
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $mapper->insertGraph($book);
        self::assertSame([10, 10], [$book->actor, $book->entries[0]->actor]);
        self::assertSame([['badge' => 5]], $this->db->select('SELECT badge FROM badges'));
        $tx->rollBack();
        self::assertSame([], $this->db->select('SELECT * FROM badges'));
        self::assertSame([], $this->db->select('SELECT * FROM books'));
        self::assertSame([], $this->db->select('SELECT * FROM entries WHERE org = 7'));
        self::assertSame([], $this->session->identityMap->getAll());
        self::assertNull($this->session->snapshotMap->get(Book::class, '1'));
        self::assertNull($this->session->snapshotMap->get(Entry::class, '3'));
        self::assertSame([99, 99], [$book->actor, $book->entries[0]->actor]);
        $work->flush();
        self::assertSame([['owner' => 1, 'badge' => 5, 'org' => 7, 'author' => 10]], $this->db->select('SELECT * FROM badges'));
        foreach ([$book, $book->entries[0]] as $item) {
            $key = (string)$item->id;
            self::assertSame($item, $this->session->identityMap->get($item::class, $key));
            self::assertSame($mapper->snapshotEntity($item), $this->session->snapshotMap->get($item::class, $key));
        }
    }

    public function testDirectCallChecksOneShotCollectionBeforeDmlAndFreezesActor(): void
    {
        $book = $this->book();
        $book->entries = (static function () {
            yield new Entry(3);
            yield new Entry(4);
        })();
        $this->mapper->insertGraph($book);
        self::assertSame(['insert covers', 'insert books', 'insert entries', 'insert entries', 'insert badges'], array_column($this->log, 0));
        self::assertSame(array_fill(0, 5, 10), array_column(array_column($this->log, 1), 'actor'));
    }

    public static function collectionsAfterRollback(): iterable
    {
        foreach (['array', 'ArrayObject', 'ArrayIterator'] as $source) {
            foreach (['replace', 'append', 'remove'] as $edit) {
                yield "$source $edit" => [$source, $edit];
            }
        }
        yield 'different container' => ['ArrayObject', 'container'];
        yield 'project collection' => ['ArrayList', 'replace'];
        yield 'aggregate with a new iterator' => ['aggregate', 'replace'];
        yield 'rewindable cursor' => ['iterator', 'replace'];
        yield 'one generator' => ['generator', 'keep'];
        yield 'different generator' => ['generator', 'container'];
        yield 'forward-only cursor' => ['forward', 'keep'];
        yield 'aggregate returning the same generator' => ['shared', 'keep'];
        yield 'iterator wrapping a generator' => ['wrapped', 'keep'];
        yield 'filtered forward-only cursor' => ['filtered', 'keep'];
        yield 'outer cursor hides the generator after reading' => ['appendIterator', 'keep'];
    }

    /** @dataProvider collectionsAfterRollback */
    public function testExplicitFlushAfterRollbackUsesTheCurrentCollectionAndOriginalActor(string $source, string $edit): void
    {
        $book = new Book(1);
        $old = new Entry(21);
        $new = new Entry(22);
        $iterator = new \ArrayIterator([$old]);
        $book->entries = match ($source) {
            'array' => [$old],
            'ArrayObject' => new \ArrayObject([$old]),
            'ArrayIterator' => $iterator,
            'ArrayList' => new ArrayList(),
            'aggregate' => new Entries($iterator),
            'iterator' => new \IteratorIterator($iterator),
            'generator' => self::yieldEntry($old),
            'forward' => new \NoRewindIterator($iterator),
            'shared' => new Entries(self::yieldEntry($old)),
            'wrapped' => new \IteratorIterator(self::yieldEntry($old)),
            'filtered' => new \CallbackFilterIterator(
                new \NoRewindIterator(new \ArrayIterator([$old, $new])),
                static fn(Entry $entry): bool => $entry->id === 21,
            ),
            'appendIterator' => new \AppendIterator(),
        };
        if ($source === 'ArrayList') {
            $book->entries->add($old);
        } elseif ($source === 'appendIterator') {
            $book->entries->append(self::yieldEntry($old));
        }
        $this->rollBackInsert($book);

        if ($edit === 'container') {
            $book->entries = $source === 'generator' ? self::yieldEntry($new) : new \ArrayObject([$new]);
        } elseif ($edit === 'append') {
            $book->entries[] = $new;
        } elseif ($edit === 'remove') {
            unset($book->entries[0]);
        } elseif ($edit === 'replace') {
            match ($source) {
                'ArrayList' => $book->entries->set(0, $new),
                'aggregate' => $book->entries->source = self::yieldEntry($new),
                'iterator' => $iterator[0] = $new,
                default => $book->entries[0] = $new,
            };
        }
        $expected = match ($edit) {
            'keep' => [$old],
            'append' => [$old, $new],
            'remove' => [],
            default => [$new],
        };
        $this->work->flush();
        $this->assertInserted($book, $expected);
        if (!in_array($old, $expected, true)) {
            self::assertSame(99, $old->actor);
            self::assertNull($this->session->identityMap->get(Entry::class, '21'));
            self::assertNull($this->session->snapshotMap->get(Entry::class, '21'));
        }
    }

    private static function yieldEntry(Entry $entry): \Generator
    {
        yield $entry;
    }

    public static function appendedCollections(): array
    {
        return [
            'two repeatable parts' => ['repeatable'],
            'changed repeatable tail' => ['edited'],
            'forward-only tail' => ['cursor-last'],
            'forward-only head' => ['cursor-first'],
            'generator tail' => ['generator'],
            'marked tail' => ['marked-tail'],
            'marked composite' => ['marked'],
            'forward-only wrapper' => ['wrapped'],
        ];
    }

    /** @dataProvider appendedCollections */
    public function testAppendIteratorAfterRollbackReplaysOnlySinglePassComposites(string $kind): void
    {
        $book = new Book(1);
        $head = new \ArrayIterator([$first = new Entry(21)]);
        $tail = new \ArrayIterator([$second = new Entry(22)]);
        $items = $kind === 'marked'
            ? new class extends \AppendIterator implements SinglePassCollection {}
            : new \AppendIterator();
        $items->append($kind === 'cursor-first' ? new \NoRewindIterator($head) : $head);
        $items->append(match ($kind) {
            'cursor-last', 'marked', 'wrapped' => new \NoRewindIterator($tail),
            'generator' => self::yieldEntry($second),
            'marked-tail' => new class([$second]) extends \ArrayIterator implements SinglePassCollection {},
            default => $tail,
        });
        $book->entries = $kind === 'wrapped' ? new \NoRewindIterator($items) : $items;
        $this->rollBackInsert($book);
        if ($kind === 'edited') {
            $tail[0] = $second = new Entry(23);
        } elseif ($kind === 'marked-tail') {
            // One single-pass part fixes the membership of the whole sequence.
            $head[0] = new Entry(23);
        }
        $this->work->flush();
        $this->assertInserted($book, [$first, $second]);
        $absent = $kind === 'edited' ? '22' : '23';
        self::assertNull($this->session->identityMap->get(Entry::class, $absent));
        self::assertNull($this->session->snapshotMap->get(Entry::class, $absent));
    }

    public function testNestedAppendIteratorReplaysTheFilteredSequenceInOrder(): void
    {
        $book = new Book(1);
        $items = new \AppendIterator();
        $items->append(new \ArrayIterator([$first = new Entry(21)]));
        $nested = new \AppendIterator();
        $nested->append(new \ArrayIterator([new Entry(24, tenant: 8)]));
        $tail = new \ArrayIterator([$second = new Entry(23)]);
        $nested->append(new \IteratorIterator(new \NoRewindIterator($tail)));
        $items->append($nested);
        $items->append(new \ArrayIterator([$third = new Entry(22)]));
        $visited = [];
        $book->entries = new \CallbackFilterIterator($items, static function (Entry $entry) use (&$visited): bool {
            $visited[] = $entry->id;
            return $entry->tenant === 7;
        });
        $this->rollBackInsert($book);
        $this->work->flush();
        self::assertSame([21, 24, 23, 22], $visited);
        $this->assertInserted($book, [$first, $second, $third]);
    }

    public function testTwoBranchesCanShareARepeatableIteratorWithoutFormingACycle(): void
    {
        $book = new Book(1);
        $shared = new \AppendIterator();
        $shared->append($entries = new \ArrayIterator([$first = new Entry(21), new Entry(22)]));
        $book->entries = new \AppendIterator();
        $book->entries->append(new \LimitIterator($shared, 0, 1));
        $book->entries->append(new \LimitIterator($shared, 1, 1));
        $this->rollBackInsert($book);
        $entries[1] = $replacement = new Entry(23);
        $this->work->flush();
        $this->assertInserted($book, [$first, $replacement]);
    }

    public function testReplayedTailIsCheckedAgainBeforeAnyWrite(): void
    {
        $book = new Book(1);
        $items = new \AppendIterator();
        $items->append(new \ArrayIterator([$first = new Entry(21)]));
        $items->append(new \NoRewindIterator(new \ArrayIterator([$second = new Entry(22)])));
        $book->entries = new Entries($items);
        $this->rollBackInsert($book);
        $second->tenant = 8;
        try {
            $this->work->flush();
            self::fail('The replayed child now belongs to a different tenant.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('tenant', $error->getMessage());
        }
        self::assertSame([], $this->log);
        self::assertSame(1, $this->work->pendingCount());
        $second->tenant = 7;
        $this->work->flush();
        $this->assertInserted($book, [$first, $second]);
    }

    public function testReplacementWithTheSameKeyPublishesTheNewInstance(): void
    {
        $book = new Book(1);
        $book->entries = new \ArrayObject([$old = new Entry(21)]);
        $this->rollBackInsert($book);
        $book->entries[0] = $replacement = new Entry(21);
        $this->work->flush();
        $this->assertInserted($book, [$replacement]);
        self::assertSame(99, $old->actor);
    }

    private function rollBackInsert(Book $book): void
    {
        $this->db->insert("INSERT INTO entries (id, org, label) VALUES (21, 7, 'existing')");
        $this->session->setActor(10);
        $this->work->add($book);
        $this->log = [];
        try {
            $this->work->flush();
            self::fail('The first child must conflict with the existing row.');
        } catch (\PDOException $error) {
            self::assertStringContainsString('UNIQUE constraint failed: entries.', $error->getMessage());
        }
        self::assertSame(['insert books', 'insert entries'], array_column($this->log, 0));
        self::assertSame([1, 21], array_column(array_column($this->log, 1), 'id'));
        self::assertSame(0, $this->db->getTransactionManager()->getLevel());
        self::assertSame(0, $this->work->retryStats()['lastFlushRetries']);
        self::assertSame(1, $this->work->pendingCount());
        self::assertSame([], $this->db->select('SELECT id FROM books'));
        self::assertSame([], $this->session->identityMap->getAll());
        self::assertNull($this->session->snapshotMap->get(Book::class, '1'));
        self::assertNull($this->session->snapshotMap->get(Entry::class, '21'));
        self::assertSame(99, $book->actor);
        $this->db->delete('DELETE FROM entries WHERE org = 7 AND id = 21');
        $this->session->setActor(72);
        $this->log = [];
    }

    /** @param list<Entry> $expected */
    private function assertInserted(Book $book, array $expected): void
    {
        self::assertSame(0, $this->work->pendingCount());
        self::assertSame(0, $this->db->getTransactionManager()->getLevel());
        $this->work->flush();
        $calls = [[
            'insert books', ['id' => 1, 'label' => 'book', 'tenant' => 7, 'actor' => 10],
            'INSERT INTO books (id, label, author, org) VALUES (:id, :label, :actor, :tenant)',
        ]];
        $rows = [];
        foreach ($expected as $entry) {
            $calls[] = [
                'insert entries', ['id' => $entry->id, 'label' => 'entry', 'tenant' => 7, 'actor' => 10],
                'INSERT INTO entries (id, label, owner, author, org) VALUES (:id, :label, 1, :actor, :tenant)',
            ];
            $rows[] = ['id' => $entry->id, 'owner' => 1, 'author' => 10];
        }
        self::assertSame($calls, $this->log);
        self::assertSame([['id' => 1, 'org' => 7, 'author' => 10]], $this->db->select('SELECT id, org, author FROM books'));
        // The DML log follows the collection. The verification query orders rows by ID.
        usort($rows, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);
        self::assertSame($rows, $this->db->select('SELECT id, owner, author FROM entries WHERE org = 7 ORDER BY id'));
        self::assertSame([['id' => 3]], $this->db->select('SELECT id FROM entries WHERE org = 8'));
        foreach ([$book, ...$expected] as $item) {
            self::assertSame(10, $item->actor);
            self::assertSame($item, $this->session->identityMap->get($item::class, (string)$item->id));
            self::assertSame($this->mapper->snapshotEntity($item), $this->session->snapshotMap->get($item::class, (string)$item->id));
        }
    }

    public function testReplacementWithAnInvalidGrandchildStopsBeforeDmlAndCanBeCorrected(): void
    {
        $book = new Book(1);
        $book->entries = new \ArrayObject([new Entry(21)]);
        $this->rollBackInsert($book);
        $replacement = new Entry(22);
        $replacement->stamp = new Stamp(23, tenant: 8);
        $book->entries[0] = $replacement;
        try {
            $this->work->flush(FlushOptions::withoutTransaction());
            self::fail('New grandchildren must pass the same preflight as the original graph.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('tenant', $error->getMessage());
        }
        self::assertSame([], $this->log);
        self::assertSame(1, $this->work->pendingCount());
        $replacement->stamp = new Stamp(24);
        $this->work->flush();
        self::assertSame([1, 22, 24], array_column(array_column($this->log, 1), 'id'));
        self::assertSame([10, 10, 10], array_column(array_column($this->log, 1), 'actor'));
        self::assertSame([['id' => 24, 'author' => 10]], $this->db->select('SELECT id, author FROM stamps'));
        self::assertSame($replacement->stamp, $this->session->identityMap->get(Stamp::class, '24'));
        self::assertSame(0, $this->work->pendingCount());
    }

    public function testOneFlushWritesPreciselyTheValidatedArrayEvenWhenALoggerReplacesIt(): void
    {
        $book = new Book(1);
        $book->entries = [$entry = new Entry(21)];
        $this->afterBookInsert = static function () use ($book): void {
            $book->entries = new \ArrayObject([new Entry(22)]);
        };
        $this->work->add($book);
        $this->work->flush();
        self::assertSame(22, $book->entries[0]->id);
        $this->assertInserted($book, [$entry]);
    }

    public function testCollectionMembershipDoesNotFollowAReassignedPhpReference(): void
    {
        $book = new Book(1);
        $entry = $slot = new Entry(21);
        $book->entries = [&$slot];
        $this->afterBookInsert = static function () use (&$slot): void {
            $slot = new Entry(22);
        };
        $this->work->add($book);
        $this->work->flush();
        self::assertSame(22, $book->entries[0]->id);
        $this->assertInserted($book, [$entry]);
    }

    public function testAutomaticRetryReusesTheValidatedCollectionAfterRollback(): void
    {
        // Treat a real SQLite constraint violation as transient for this test.
        $this->work->setRetryPolicy(new RetryPolicy(maxRetries: 1, sqlStates: ['23000']));
        $this->db->insert("INSERT INTO entries (id, org, label) VALUES (21, 7, 'existing')");
        $this->session->setActor(10);
        $this->log = [];
        $book = new Book(1);
        $entries = new Entries(self::yieldEntry($entry = new Entry(21)));
        $book->entries = $entries;
        $this->afterBookInsert = function () use ($book): void {
            $this->db->getTransactionManager()->addAfterRollbackCallback(function () use ($book): void {
                $this->db->delete('DELETE FROM entries WHERE org = 7 AND id = 21');
                $this->session->setActor(72);
                $book->entries = [new Entry(22)];
            });
        };
        $this->work->add($book);
        $this->work->flush();
        self::assertSame(1, $this->work->retryStats()['lastFlushRetries']);
        self::assertSame(1, $entries->reads);
        self::assertSame(22, $book->entries[0]->id);
        self::assertSame('delete entries', $this->log[2][0]);
        self::assertSame(array_slice($this->log, 0, 2), array_slice($this->log, 3));
        $this->log = array_slice($this->log, 3);
        $this->assertInserted($book, [$entry]);
    }

    public function testAutomaticRetryRechecksTheTenantOfTheOriginalChildBeforeAnyNewDml(): void
    {
        $this->work->setRetryPolicy(new RetryPolicy(maxRetries: 1, sqlStates: ['23000']));
        $this->db->insert('INSERT INTO entries (id, org) VALUES (21, 7)');
        $this->session->setActor(10);
        $this->log = [];
        $book = new Book(1);
        $book->entries = [$original = new Entry(21)];
        $this->afterBookInsert = function () use ($book, $original): void {
            $this->db->getTransactionManager()->addAfterRollbackCallback(static function () use ($book, $original): void {
                $original->tenant = 8;
                $book->entries = [new Entry(22)];
            });
        };
        $this->work->add($book);
        try {
            $this->work->flush();
            self::fail('The captured child changed tenant during rollback.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('tenant', $error->getMessage());
        }
        self::assertSame(['insert books', 'insert entries'], array_column($this->log, 0));
        self::assertSame(1, $this->work->pendingCount());
        self::assertSame([], $this->session->identityMap->getAll());
        self::assertSame([], $this->db->select('SELECT * FROM books'));
        $this->db->delete('DELETE FROM entries WHERE org = 7');
        $this->log = [];
        $this->work->flush();
        $this->assertInserted($book, $book->entries);
    }

    public function testTransactionalRestoresTheQueueAndReplaysOnlyTheConsumedParentCursor(): void
    {
        $xml = str_replace(
            ['classPrefix="Books"', '<association property="stamp"'],
            ['classPrefix="Nested"', '<collection property="stamps"'],
            self::XML,
        );
        $mapper = $this->writer($xml, $this->session);
        $work = $this->unitOfWork($mapper);
        $book = new Book(1);
        $entry = new Entry(21);
        $book->entries = self::yieldEntry($entry);
        $entry->stamps = new \ArrayObject([new Stamp(31)]);
        $work->add($book);
        $abort = new \RuntimeException('rollback after a successful inner flush');
        try {
            $work->transactional(static function (UnitOfWork $inside) use ($abort): void {
                $inside->flush(FlushOptions::joinExisting());
                throw $abort;
            });
            self::fail('Expected the outer transaction to abort.');
        } catch (\RuntimeException $error) {
            self::assertSame($abort, $error);
        }
        self::assertSame([1, 21, 31], array_column(array_column($this->log, 1), 'id'));
        self::assertSame(1, $work->pendingCount());
        self::assertSame([], $this->session->identityMap->getAll());
        self::assertNull($this->session->snapshotMap->get(Stamp::class, '31'));
        self::assertSame([], $this->db->select('SELECT * FROM stamps'));
        $this->log = [];
        $this->session->setActor(72);
        $entry->stamps[0] = $stamp = new Stamp(32);
        $work->flush();
        self::assertSame([1, 21, 32], array_column(array_column($this->log, 1), 'id'));
        self::assertSame([10, 10, 10], array_column(array_column($this->log, 1), 'actor'));
        self::assertSame([['id' => 32, 'author' => 10]], $this->db->select('SELECT id, author FROM stamps'));
        self::assertSame($stamp, $this->session->identityMap->get(Stamp::class, '32'));
        self::assertSame($mapper->snapshotEntity($stamp), $this->session->snapshotMap->get(Stamp::class, '32'));
        self::assertSame(0, $work->pendingCount());
    }

    public function testDiscriminatorUpdateForwardsTheContextPastTheOptionalFieldMask(): void
    {
        $base = <<<'XML'
            <resultMap id="Item" type="Test\Integration\RelationContext\Item">
              <id property="id" column="id"/>
              <result property="kind" column="kind"/>
              <discriminator column="kind" default="error">
                <case value="entry" resultMap="Entry"/>
              </discriminator>
            </resultMap>
            XML;
        $xml = str_replace(
            ['classPrefix="Books"', 'property="entries" resultMap="Entry"', '<resultMap id="Entry"'],
            ['classPrefix="Variants"', 'property="entries" resultMap="Item"', $base . '<resultMap id="Entry"'],
            self::XML,
        );
        $mapper = $this->writer($xml, $this->session);
        $work = $this->unitOfWork($mapper);
        $this->db->insert('INSERT INTO books (id, org) VALUES (1, 7)');
        $this->db->insert('INSERT INTO entries (id, org) VALUES (21, 7), (22, 7)');
        $this->db->update("CREATE TRIGGER block_entry BEFORE UPDATE ON entries WHEN OLD.id = 21
            BEGIN SELECT RAISE(ABORT, 'blocked entry'); END");
        $this->session->setActor(10);
        $book = new Book(1);
        $book->entries = new \ArrayObject([new Entry(21)]);
        $work->persist($book);
        try {
            $work->flush();
            self::fail('The subtype update must reach the trigger.');
        } catch (\PDOException $error) {
            self::assertStringContainsString('blocked entry', $error->getMessage());
        }
        self::assertSame(1, $work->pendingCount());
        self::assertSame([], $this->session->identityMap->getAll());
        self::assertNull($this->session->snapshotMap->get(Item::class, '21'));
        $book->entries[0] = $entry = new Entry(22);
        $work->attach($entry);
        $this->session->setActor(72);
        $this->log = [];
        $work->flush();
        $work->flush();
        self::assertSame(['update books', 'update entries', 'delete badges'], array_column($this->log, 0));
        self::assertSame(['label' => 'entry', 'id' => 22, 'tenant' => 7, 'actor' => 10], $this->log[1][1]);
        self::assertSame([['id' => 22, 'author' => 10]], $this->db->select('SELECT id, author FROM entries WHERE author IS NOT NULL'));
        self::assertSame($entry, $this->session->identityMap->get(Item::class, '22'));
        self::assertSame($mapper->snapshotEntity($entry), $this->session->snapshotMap->get(Item::class, '22'));
        self::assertSame(0, $work->pendingCount());
    }

    public static function interruptedCollections(): array
    {
        return ['single cursor' => [false], 'cursor after a repeatable part' => [true]];
    }

    /** @dataProvider interruptedCollections */
    public function testFailedForwardOnlyReadCannotResumeFromTheMiddle(bool $composite): void
    {
        $book = new Book(1);
        $cursor = new \NoRewindIterator((static function () {
            yield new Entry(21);
            throw new \RuntimeException('incomplete input');
        })());
        if ($composite) {
            $book->entries = new \AppendIterator();
            $book->entries->append(new \ArrayIterator([new Entry(20)]));
            $book->entries->append($cursor);
        } else {
            $book->entries = $cursor;
        }
        $this->work->add($book);
        try {
            $this->work->flush();
            self::fail('Expected the source failure.');
        } catch (\RuntimeException $error) {
            self::assertSame('incomplete input', $error->getMessage());
        }
        try {
            $this->work->flush();
            self::fail('The exhausted cursor must not authorize an incomplete write.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('incomplete', $error->getMessage());
        }
        self::assertSame([], $this->log);
        self::assertSame(1, $this->work->pendingCount());
        $book->entries = self::yieldEntry($entry = new Entry(22));
        $this->work->flush();
        $this->assertInserted($book, [$entry]);
    }

    public function testSinglePassAggregateIsNeverAskedForASecondIterator(): void
    {
        $book = new Book(1);
        $entry = new Entry(21);
        $book->entries = new class($entry) implements \IteratorAggregate, SinglePassCollection {
            private bool $consumed = false;

            public function __construct(private Entry $entry) {}

            public function getIterator(): \Traversable
            {
                if ($this->consumed) {
                    throw new \LogicException('The aggregate is exhausted.');
                }
                $this->consumed = true;
                return new \ArrayIterator([$this->entry]);
            }
        };
        $this->rollBackInsert($book);
        $this->work->flush();
        $this->assertInserted($book, [$entry]);
    }

    public function testARepeatableSourceFailureNeverFallsBackToThePreviousChildren(): void
    {
        $book = new Book(1);
        $book->entries = $entries = new Entries(self::yieldEntry(new Entry(21)));
        $this->rollBackInsert($book);
        $entries->source = (static function () {
            yield new Entry(22);
            throw new \RuntimeException('failed refresh');
        })();
        try {
            $this->work->flush();
            self::fail('A refresh failed before the complete collection was available.');
        } catch (\RuntimeException $error) {
            self::assertSame('failed refresh', $error->getMessage());
        }
        self::assertSame([], $this->log);
        self::assertSame(1, $this->work->pendingCount());
        $entries->source = self::yieldEntry($replacement = new Entry(23));
        $this->work->flush();
        self::assertSame(3, $entries->reads);
        $this->assertInserted($book, [$replacement]);
    }

    public function testCircularIteratorIsRejectedBeforeDmlAndCanBeReplaced(): void
    {
        $this->assertCircularIteratorRejected(new class implements \IteratorAggregate {
            private bool $read = false;

            public function getIterator(): \Traversable
            {
                if ($this->read) {
                    throw new \RuntimeException('Iterator cycle was followed twice.');
                }
                $this->read = true;
                return $this;
            }
        });
    }

    public function testAppendIteratorChecksForCyclesEvenAfterASinglePassPart(): void
    {
        $items = new \AppendIterator();
        $items->append(new \NoRewindIterator(new \ArrayIterator([new Entry(21)])));
        // Expose a back edge without entering an infinite loop if detection fails.
        $items->append(new class($items) extends \IteratorIterator {
            private bool $visited = false;

            public function __construct(private \AppendIterator $parent)
            {
                parent::__construct(new \ArrayIterator([new Entry(22)]));
            }

            public function getInnerIterator(): \Iterator
            {
                if ($this->visited) {
                    throw new \RuntimeException('Iterator cycle was followed twice.');
                }
                $this->visited = true;
                return $this->parent;
            }
        });
        $this->assertCircularIteratorRejected($items);
    }

    private function assertCircularIteratorRejected(\Traversable $items): void
    {
        $book = new Book(1);
        $book->entries = $items;
        $this->work->add($book);
        try {
            $this->work->flush();
            self::fail('Circular iterator.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('Circular collection', $error->getMessage());
        }
        self::assertSame([], $this->log);
        self::assertSame(1, $this->work->pendingCount());
        $book->entries = [$entry = new Entry(22)];
        $this->work->flush();
        $this->assertInserted($book, [$entry]);
    }

    public static function plainCollections(): array
    {
        return [
            'generator' => ['generator'],
            'forward-only' => ['cursor'],
            'mutable' => ['mutable'],
            'forward-only middle part' => ['composite'],
            'repeatable parts stream until the conflict' => ['streamed'],
        ];
    }

    /** @dataProvider plainCollections */
    public function testUnscopedGraphRetriesTheWholeCollectionAfterALateFailure(string $kind): void
    {
        $session = new SessionContext();
        $mapper = $this->writer(<<<'XML'
            <mapper namespace="Test\Integration\RelationContext" classPrefix="Plain" interface="Test\Integration\RelationContext\PlainBooks">
              <resultMap id="Book" type="Test\Integration\RelationContext\Book" insert="addBook">
                <id property="id" column="id"/>
                <collection property="entries" resultMap="Entry" columnPrefix="e_" ownership="owned"/>
              </resultMap>
              <resultMap id="Entry" type="Test\Integration\RelationContext\Entry" insert="addEntry">
                <id property="id" column="id"/>
                <result property="label" column="label"/>
              </resultMap>
              <insert id="addBook">INSERT INTO books (id, org) VALUES (#{id}, 7)</insert>
              <insert id="addEntry">INSERT INTO entries (id, label, org) VALUES (#{id}, #{label}, 7)</insert>
            </mapper>
            XML, $session);
        $work = $this->unitOfWork($mapper);
        $book = new Book(1);
        $expected = [new Entry(21), new Entry(22)];
        $book->entries = match ($kind) {
            'cursor' => new \NoRewindIterator(new \ArrayIterator($expected)),
            'generator' => (static function () use ($expected) { yield from $expected; })(),
            'mutable' => new \ArrayIterator($expected),
            'composite', 'streamed' => new \AppendIterator(),
        };
        if ($kind === 'composite') {
            $expected[] = new Entry(23);
            $book->entries->append(new \ArrayIterator([$expected[0]]));
            $book->entries->append(new \NoRewindIterator(new \ArrayIterator([$expected[1]])));
            $book->entries->append(new \ArrayIterator([$expected[2]]));
        } elseif ($kind === 'streamed') {
            $book->entries->append(new \ArrayIterator($expected));
            $tailReads = 0;
            $book->entries->append(new \CallbackFilterIterator(
                new \ArrayIterator([new Entry(24)]),
                static function () use (&$tailReads): bool {
                    ++$tailReads;
                    return false;
                },
            ));
        }
        $this->db->insert('INSERT INTO entries (id, org) VALUES (:id, 7)', ['id' => $expected[array_key_last($expected)]->id]);
        $work->add($book);
        $this->log = [];
        try {
            $work->flush();
            self::fail('Conflict on the last child.');
        } catch (\PDOException $error) {
            self::assertStringContainsString('UNIQUE constraint failed: entries.', $error->getMessage());
        }
        self::assertSame([1, ...array_column($expected, 'id')], array_column(array_column($this->log, 1), 'id'));
        self::assertSame(1, $work->pendingCount());
        self::assertSame([], $session->identityMap->getAll());
        self::assertNull($session->snapshotMap->get(Entry::class, '21'));
        if ($kind === 'streamed') {
            self::assertSame(0, $tailReads);
        }
        $this->db->delete('DELETE FROM entries WHERE org = 7');
        $this->log = [];
        if ($kind === 'mutable') {
            $book->entries[1] = $expected[1] = new Entry(23);
        }
        $work->flush();
        $work->flush();
        if ($kind === 'streamed') {
            self::assertSame(1, $tailReads);
        }
        self::assertSame(0, $work->pendingCount());
        self::assertSame([1, ...array_column($expected, 'id')], array_column(array_column($this->log, 1), 'id'));
        self::assertSame(array_column($expected, 'id'), array_column($this->db->select('SELECT id FROM entries WHERE org = 7 ORDER BY id'), 'id'));
        foreach ($expected as $entry) {
            self::assertSame($entry, $session->identityMap->get(Entry::class, (string)$entry->id));
            self::assertSame($mapper->snapshotEntity($entry), $session->snapshotMap->get(Entry::class, (string)$entry->id));
        }
    }

    public function testClearingTheQueueReleasesTheOnlyReplayOfAConsumedSource(): void
    {
        $book = new Book(1);
        $book->entries = (static function () use (&$reference) {
            $item = new Entry(21);
            $reference = \WeakReference::create($item);
            yield $item;
            yield new Entry(22); // The generator itself can retain its last yielded value.
        })();
        $this->rollBackInsert($book);
        self::assertNotNull($reference->get());
        $this->work->clear();
        self::assertNull($reference->get());
        self::assertSame(0, $this->work->pendingCount());
    }

    public function testLaterPersistAllChunkReadsItsCollectionOnlyOnce(): void
    {
        $first = new Book(1);
        $last = new Book(2);
        $entry = new Entry(21);
        $last->entries = [$entry];
        $this->work->add($first);
        $this->work->add($last);
        $this->work->flush();
        $this->log = [];
        $this->session->setActor(16);
        $entry->label = 'updated';
        $last->entries = $entries = new Entries(self::yieldEntry($entry));
        self::assertSame(2, $this->work->persistAll([$first, $last], flushEvery: 1));
        $this->work->flush();
        self::assertSame(1, $entries->reads);
        self::assertSame(['update books', 'delete badges', 'update books', 'update entries', 'delete badges'], array_column($this->log, 0));
        self::assertSame([16, 16, 16], array_column(array_column($this->log, 1), 'actor'));
        self::assertSame([['label' => 'updated', 'author' => 16]], $this->db->select('SELECT label, author FROM entries WHERE org = 7'));
        self::assertSame($entry, $this->session->identityMap->get(Entry::class, '21'));
        self::assertSame($this->mapper->snapshotEntity($entry), $this->session->snapshotMap->get(Entry::class, '21'));
        self::assertSame(0, $this->work->pendingCount());
    }

    public function testReplacingLinksAfterRollbackValidatesTheNewTargetsBeforeUnlinking(): void
    {
        $book = new Book(1);
        $book->badges = new \ArrayObject([new Badge(5)]);
        $this->work->add($book);
        $this->work->flush();
        $this->session->setActor(12);
        $book->badges[] = new Badge(5);
        $this->work->persist($book);
        try {
            $this->work->flush();
            self::fail('Duplicate link.');
        } catch (\PDOException $error) {
            self::assertStringContainsString('UNIQUE constraint failed: badges.', $error->getMessage());
        }
        self::assertSame([['badge' => 5, 'author' => 10]], $this->db->select('SELECT badge, author FROM badges'));
        $this->log = [];
        $book->badges->exchangeArray([new Badge(6, tenant: 8)]);
        try {
            $this->work->flush();
            self::fail('The replacement belongs to another tenant.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('tenant', $error->getMessage());
        }
        self::assertSame([], $this->log);
        self::assertSame(1, $this->work->pendingCount());
        $book->badges[0] = new Badge(7);
        $this->work->flush();
        self::assertSame(['update books', 'delete badges', 'insert badges'], array_column($this->log, 0));
        self::assertSame([['owner' => 1, 'badge' => 7, 'org' => 7, 'author' => 12]], $this->db->select('SELECT * FROM badges'));
        self::assertSame(0, $this->work->pendingCount());
    }

    public function testMissingLinkCollectionCannotBeMistakenForAnExplicitEmptyList(): void
    {
        $book = new Book(1);
        $book->badges = [new Badge(5)];
        $this->work->add($book);
        $this->work->flush();
        unset($book->badges);
        $this->work->persist($book);
        $this->log = [];
        try {
            $this->work->flush(FlushOptions::withoutTransaction());
            self::fail('Missing input must not authorize an unlink.');
        } catch (\UnexpectedValueException $error) {
            self::assertStringContainsString('link collection badges', $error->getMessage());
        }
        self::assertSame([], $this->log);
        self::assertSame([['badge' => 5]], $this->db->select('SELECT badge FROM badges'));
        self::assertSame(1, $this->work->pendingCount());
        $book->badges = [];
        $this->work->flush();
        self::assertSame(['update books', 'delete badges'], array_column($this->log, 0));
        self::assertSame([], $this->db->select('SELECT badge FROM badges'));
        self::assertSame(0, $this->work->pendingCount());
    }

    public function testOrphanRemovalsOnlyRequireTenantAndInvalidateSnapshots(): void
    {
        $book = $this->book();
        $book->entries[] = new Entry(6);
        $this->mapper->insertGraph($book);
        $this->log = [];
        $this->session->setActor(null);
        $this->work->removeOrphans($book, 'entries', [$book->entries[0]]);
        $this->work->flush();
        self::assertNull($this->session->snapshotMap->get(Entry::class, '3'));
        self::assertNotNull($this->session->snapshotMap->get(Entry::class, '6'));
        $this->session->setActor(null);
        $this->work->removeOrphansByOwner($book, 'entries');
        $this->work->flush();
        self::assertNull($this->session->snapshotMap->get(Entry::class, '6'));
        self::assertSame(['delete entries', 'delete entries'], array_column($this->log, 0));
        self::assertSame([7, 7], array_column(array_column($this->log, 1), 'tenant'));
        self::assertSame([['org' => 8]], $this->db->select('SELECT org FROM entries'));
    }

    public function testDirectOrphanRemovalChecksTheEntireCursorBeforeDeleting(): void
    {
        $book = new Book(1);
        $book->entries = [$first = new Entry(21), $second = new Entry(22)];
        $this->mapper->insertGraph($book);
        $this->log = [];
        $second->tenant = 8;
        try {
            $this->mapper->removeOrphans($book, 'entries', new \NoRewindIterator(new \ArrayIterator($book->entries)));
            self::fail('The last orphan belongs to another tenant.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('tenant', $error->getMessage());
        }
        self::assertSame([], $this->log);
        $second->tenant = 7;
        $this->mapper->removeOrphans($book, 'entries', self::yieldEntry($first));
        self::assertSame(['delete entries'], array_column($this->log, 0));
        self::assertSame([['id' => 22]], $this->db->select('SELECT id FROM entries WHERE org = 7'));
        self::assertNull($this->session->identityMap->get(Entry::class, '21'));
        self::assertNull($this->session->snapshotMap->get(Entry::class, '21'));
        self::assertSame($second, $this->session->identityMap->get(Entry::class, '22'));
    }

    public function testAnAuditedDetachRequiresActorBeforeAnyDelete(): void
    {
        $book = $this->book();
        $this->mapper->insertGraph($book);
        $this->log = [];
        $this->session->setActor(null);
        $this->work->remove($book);
        $this->session->setActor(8);
        try {
            $this->work->flush();
            self::fail('Missing detach actor');
        } catch (\LogicException $error) {
            self::assertStringContainsString('actor', $error->getMessage());
        }
        self::assertSame([], $this->log);
        self::assertSame(1, $this->work->pendingCount());
        self::assertSame($book, $this->session->identityMap->get(Book::class, '1'));
    }

    public function testRelationBatchCannotReceiveExtraScalarPolicyArguments(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("insertBatch statement 'putEntries' must have exactly one parameter");
        (new MappingCompiler())->compileXml(str_replace(
            ['\RelationContext\Batch"', 'id="putEntries" applyTenantScope="false"'],
            ['\RelationContext\InvalidBatch"', 'id="putEntries"'],
            self::BATCH,
        ));
    }

    public static function batchCollections(): array
    {
        return ['array' => ['array'], 'changed collection' => ['mutable'], 'cursor' => ['cursor']];
    }

    /** @dataProvider batchCollections */
    public function testScopedOwnerWithGlobalBatchRollsBackTheSecondChunkAndEvictsOnlyAfterCommit(string $kind): void
    {
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $this->db->update('CREATE TABLE catalogue (id INTEGER PRIMARY KEY, label TEXT)');
        $this->db->insert("INSERT INTO catalogue VALUES (1, 'old'), (3, 'third'), (4, 'fourth')");
        // A primary-key lookup belongs to an unfiltered reader. This catalogue is shared by all books.
        $catalogue = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration\RelationContext" classPrefix="Catalogue" interface="Test\Integration\RelationContext\Catalogue">
              <resultMap id="Entry" type="Test\Integration\RelationContext\Entry" cacheUsage="nonstrict_read_write" cacheRegion="catalogue">
                <id property="id" column="id"/>
                <result property="label" column="label"/>
              </resultMap>
              <select id="findEntry" resultMap="Entry" lookup="primaryKey">
                SELECT id, label FROM catalogue WHERE id = #{id}
              </select>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($catalogue));
        $reader = CatalogueRegistry::create($this->clients, new SessionContext(), $cache);
        CatalogueRegistry::create($this->clients, $this->session, $cache);
        self::assertSame('old', $reader->findEntry(1)->label);
        self::assertSame('third', $reader->findEntry(3)->label);
        self::assertSame('fourth', $reader->findEntry(4)->label);
        self::assertTrue($reader->containsEntity(Entry::class, 1));
        $this->db->delete('DELETE FROM catalogue');
        $this->db->update("CREATE TRIGGER block_last BEFORE INSERT ON catalogue WHEN NEW.id = 3
            BEGIN SELECT RAISE(ABORT, 'blocked last chunk'); END");
        $mapper = $this->writer(self::BATCH, $this->session);
        $work = $this->unitOfWork($mapper);
        $book = new Book(1);
        $expected = [new Entry(1), new Entry(2), new Entry(3)];
        $book->entries = match ($kind) {
            'array' => $expected,
            'mutable' => new \ArrayObject($expected),
            'cursor' => new \NoRewindIterator(new \ArrayIterator($expected)),
        };
        $this->log = [];
        $work->add($book);
        try {
            $work->flush();
            self::fail('Expected a failed last chunk.');
        } catch (\Throwable $error) {
            self::assertStringContainsString('blocked last chunk', $error->getMessage());
        }
        $calls = $this->log;
        self::assertSame(['insert books', 'insert catalogue', 'insert catalogue'], array_column($calls, 0));
        self::assertSame(7, $calls[0][1]['tenant']);
        self::assertSame([1, 'entry', 2, 'entry'], array_values($calls[1][1]));
        self::assertSame([3, 'entry'], array_values($calls[2][1]));
        self::assertSame([], $this->db->select('SELECT * FROM books'));
        self::assertSame([], $this->db->select('SELECT * FROM catalogue'));
        self::assertSame([], $this->session->identityMap->getAll());
        self::assertNull($this->session->snapshotMap->get(Entry::class, '1'));
        self::assertTrue($reader->containsEntity(Entry::class, 1));
        self::assertSame(1, $work->pendingCount());

        $this->db->update('DROP TRIGGER block_last');
        if ($kind === 'mutable') {
            $book->entries[2] = $expected[2] = new Entry(4);
            $calls[2][1][array_key_first($calls[2][1])] = 4;
        }
        $this->log = [];
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $work->flush(FlushOptions::joinExisting());
        self::assertTrue($reader->containsEntity(Entry::class, 1));
        self::assertTrue($reader->containsEntity(Entry::class, 3));
        self::assertTrue($reader->containsEntity(Entry::class, 4));
        $tx->commit();
        self::assertFalse($reader->containsEntity(Entry::class, 1));
        self::assertSame($kind === 'mutable', $reader->containsEntity(Entry::class, 3));
        self::assertSame($kind !== 'mutable', $reader->containsEntity(Entry::class, 4));
        $work->flush();
        self::assertSame($calls, $this->log);
        self::assertSame(0, $work->pendingCount());
        self::assertSame(array_column($expected, 'id'), array_column($this->db->select('SELECT id FROM catalogue ORDER BY id'), 'id'));
        foreach ($expected as $entry) {
            self::assertSame($entry, $this->session->identityMap->get(Entry::class, (string)$entry->id));
            self::assertSame($mapper->snapshotEntity($entry), $this->session->snapshotMap->get(Entry::class, (string)$entry->id));
        }
    }

    public function testMissingActorOnAnUnrelatedAutoUpdateStopsTheWholeGraph(): void
    {
        $book = $this->book();
        $other = new Entry(8);
        $this->work->add($book);
        $this->work->add($other);
        $this->work->flush();
        $this->log = [];
        $this->session->setActor(12);
        $this->work->persist($book);
        $other->label = 'independent';
        $this->session->setActor(null);
        try {
            $this->work->flush();
            self::fail('Only updates owned by the scheduled graph may inherit its actor.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('actor', $error->getMessage());
        }
        self::assertSame([], $this->log);
    }

    public static function actorAtFlush(): array
    {
        return ['changed' => [13], 'cleared' => [null]];
    }

    /** @dataProvider actorAtFlush */
    public function testOneContextAcrossBothOrdersNestedGraphLinksAndDetach(?int $actor): void
    {
        $book = $this->book();
        $this->work->add($book);
        $this->session->setActor(11);
        $this->work->flush();
        self::assertSame(['insert covers', 'insert books', 'insert entries', 'insert stamps', 'insert badges'], array_column($this->log, 0));
        self::assertSame(array_fill(0, 5, 10), array_column(array_column($this->log, 1), 'actor'));
        self::assertSame(array_fill(0, 5, 7), array_column(array_column($this->log, 1), 'tenant'));
        self::assertSame([10, 10, 10, 10], [$book->actor, $book->cover->actor, $book->entries[0]->actor, $book->entries[0]->stamp->actor]);
        self::assertSame([['owner' => 1, 'badge' => 5, 'org' => 7, 'author' => 10]], $this->db->select('SELECT * FROM badges'));

        $this->log = [];
        $this->session->setActor(12);
        $book->label = 'new book';
        $book->entries[0]->label = 'new entry';
        $this->work->persist($book);
        $this->session->setActor($actor);
        $this->work->flush();
        $this->work->flush();
        self::assertSame(['update books', 'update entries', 'delete badges', 'insert badges'], array_column($this->log, 0));
        self::assertSame([12, 12, 12], array_column(array_column($this->log, 1), 'actor'));
        self::assertSame(12, $this->session->snapshotMap->get(Entry::class, '3')['actor']);
        self::assertSame([12, null], array_column($this->db->select('SELECT author FROM entries ORDER BY org'), 'author'));

        $this->log = [];
        $this->session->setActor(14);
        $this->work->remove($book);
        $this->session->setActor(null);
        $this->work->flush();
        self::assertSame(['delete entries', 'delete badges', 'update files', 'delete books'], array_column($this->log, 0));
        self::assertSame([14], array_column(array_column($this->log, 1), 'actor'));
        self::assertStringContainsString('org = :tenant', $this->log[2][2]);
        self::assertSame([[null, 14], [1, null]], array_map('array_values', $this->db->select('SELECT owner, author FROM files ORDER BY org')));
        self::assertSame([['org' => 8]], $this->db->select('SELECT org FROM entries'));
        self::assertNull($this->session->snapshotMap->get(Entry::class, '3'));
    }
}
