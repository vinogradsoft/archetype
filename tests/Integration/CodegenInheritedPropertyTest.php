<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

abstract class ArchiveEntry
{
    private ?int $id = null;
    private string $title = 'draft';
    private readonly ?string $reference;
    public private(set) string $kind;

    public function identifier(): ?int
    {
        return $this->id;
    }

    public function rename(string $title): void
    {
        $this->title = $title;
    }

    public function details(): array
    {
        return [$this->id, $this->title, $this->reference, $this->kind];
    }
}

abstract class TextEntry extends ArchiveEntry {}

final class Article extends TextEntry
{
    public string $body = 'Text';
}

interface ArchiveRepository
{
    public function find(int $id): ArchiveEntry;
    public function renameArticle(Article $article): void;
    public function titles(Article $article): array;
}

interface ArticleWriter
{
    public function insertArticle(Article $article): int;
}

abstract class HookedEntry
{
    public ?int $id {
        set {
            $this->id = $value;
        }
    }
}

final class UninitializedEntry extends HookedEntry {}

final class DefaultedEntry extends HookedEntry
{
    public int $assignments = 0;
    public ?int $id = null {
        set {
            ++$this->assignments;
            $this->id = $value;
        }
    }
}

interface UninitializedEntryWriter
{
    public function insertEntry(UninitializedEntry $entry): int;
}

interface DefaultedEntryWriter
{
    public function insertEntry(DefaultedEntry $entry): int;
}

/** @requires extension pdo_sqlite */
final class CodegenInheritedPropertyTest extends TestCase
{
    private ClientRegistry $clients;
    private PdoClient $db;

    protected function setUp(): void
    {
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->db->update('CREATE TABLE entries (id INTEGER PRIMARY KEY, title TEXT, reference TEXT, kind TEXT, body TEXT)');
        $this->db->insert("INSERT INTO entries VALUES (1, 'first', NULL, 'article', 'content')");
        $this->clients = new ClientRegistry();
        $this->clients->register('default', fn() => $this->db);
    }

    private function registry(): MapperRegistry
    {
        $this->generate(<<<'XML'
            <mapper namespace="Test\Integration" classPrefix="Archive" interface="Test\Integration\ArchiveRepository">
              <propertyMap id="Fields" type="Test\Integration\Article" access="reflection">
                <property name="id" cast="strict:int"/>
                <property name="title"/>
              </propertyMap>
              <resultMap id="Entry" type="Test\Integration\ArchiveEntry">
                <id property="id" column="id"/>
                <result property="kind" column="kind"/>
                <discriminator column="kind"><case value="article" resultMap="Article"/></discriminator>
              </resultMap>
              <resultMap id="Article" type="Test\Integration\Article" update="renameArticle">
                <id property="id" column="id"/>
                <result property="kind" column="kind"/>
                <result property="title" column="title"/>
                <result property="reference" column="reference"/>
                <result property="body" column="body"/>
              </resultMap>
              <select id="find" resultMap="Entry">SELECT * FROM entries WHERE id = #{id}</select>
              <select id="titles" resultType="string">SELECT title FROM entries WHERE id = #{article.id}</select>
              <update id="renameArticle">UPDATE entries SET title = #{article.title} WHERE id = #{article.id}</update>
            </mapper>
            XML);
        $context = new SessionContext();
        return new MapperRegistry([Article::class => ArchiveRegistry::create($this->clients, $context)], $context);
    }

    public function testHydrationAndDirtyCheckingUseTheDeclaringClass(): void
    {
        $registry = $this->registry();
        $mapper = $registry->getMapper(Article::class);
        $article = $mapper->find(1);
        self::assertInstanceOf(Article::class, $article);
        self::assertSame([1, 'first', null, 'article'], $article->details());
        self::assertSame('content', $article->body);
        self::assertSame(['first'], $mapper->titles($article));
        self::assertSame('first', $registry->getSnapshotMap()->get(ArchiveEntry::class, '1')['title']);
        $article->rename('edited');
        (new UnitOfWork($registry, $this->db->getTransactionManager()))->flush();
        self::assertSame(['edited'], $mapper->titles($article));
        self::assertSame($article, $mapper->find(1));
        self::assertArrayNotHasKey('title', (array)$article);
    }

    public function testRefreshChecksInitializedPrivateReadonlyValuesBeforeAssignments(): void
    {
        $this->registry();
        $constructor = new ArchiveObjectConstructor();
        $row = ['id' => 1, 'title' => 'first', 'reference' => null, 'kind' => 'article', 'body' => 'text'];
        $article = $constructor->buildForArchiveEntry($row);
        $constructor->hydrateForArchiveEntry($article, ['title' => 'second'] + $row);
        try {
            $constructor->hydrateForArchiveEntry($article, ['title' => 'third', 'reference' => 'new'] + $row);
            self::fail('A different reference must reject the refresh.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('readonly property', $error->getMessage());
        }
        self::assertSame([1, 'second', null, 'article'], $article->details());
    }

    public function testInheritedGeneratedKeyIsVisibleAndRevertedByRollback(): void
    {
        $this->generate(<<<'XML'
            <mapper namespace="Test\Integration" classPrefix="ArticleWrite" interface="Test\Integration\ArticleWriter">
              <insert id="insertArticle" keyProperty="article.id">
                INSERT INTO entries (body) VALUES (#{article.body})
              </insert>
            </mapper>
            XML);
        $mapper = ArticleWriteRegistry::create($this->clients, new SessionContext());
        $article = new Article();
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        self::assertSame(2, $mapper->insertArticle($article));
        self::assertSame(2, $article->identifier());
        self::assertSame(2, MapperHelper::readKey($article, 'id'));
        $tx->rollBack();
        self::assertNull($article->identifier());
        self::assertArrayNotHasKey('id', (array)$article);
    }

    public function testHookedKeyWithoutDefaultCannotBeRestored(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(UninitializedEntry::class . '::id with property hooks requires a default value for rollback');
        $this->generate(<<<'XML'
            <mapper namespace="Test\Integration" classPrefix="UninitializedEntry" interface="Test\Integration\UninitializedEntryWriter">
              <insert id="insertEntry" keyProperty="entry.id">INSERT INTO entries (body) VALUES ('text')</insert>
            </mapper>
            XML);
    }

    public function testHookedKeyWithDefaultRestoresRawValueWithoutCallingSetterAgain(): void
    {
        $this->generate(<<<'XML'
            <mapper namespace="Test\Integration" classPrefix="DefaultedEntry" interface="Test\Integration\DefaultedEntryWriter">
              <insert id="insertEntry" keyProperty="entry.id">INSERT INTO entries (body) VALUES ('text')</insert>
            </mapper>
            XML);
        $mapper = DefaultedEntryRegistry::create($this->clients, new SessionContext());
        $entry = new DefaultedEntry();
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        self::assertSame(2, $mapper->insertEntry($entry));
        self::assertSame(2, $entry->id);
        $tx->rollBack();
        self::assertNull($entry->id);
        self::assertSame(1, $entry->assignments);
    }

    private function generate(string $xml): void
    {
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }
}
