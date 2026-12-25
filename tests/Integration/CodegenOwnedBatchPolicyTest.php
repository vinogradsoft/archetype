<?php
declare(strict_types=1);

namespace Test\Integration\OwnedBatchPolicy;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapper\WriteGraphMapper;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class Notebook
{
    public int $id = 1;
    public iterable $pages = [];
}

class Page
{
    public string $kind = 'page';
    public int $tenant = 7;
    public int $account = 7;
    public int $author = 31;
    public int $book = 1;

    public function __construct(public int $id = 1) {}
}

final class InternalPage extends Page {}
final class Cover extends Page {}

interface Batch
{
    public function addBook(int $id, int $tenant): void;
    public function dropBook(int $id, int $tenant): void;
    public function writePages(array $items): void;
}

interface WithChildWrite extends Batch
{
    public function save(Page $page): void;
}

interface CreatorBatch
{
    public function addBook(int $id, int $actor): void;
    public function dropBook(int $id): void;
    public function writePages(array $items): void;
}

interface Individual
{
    public function addBook(int $id, int $tenant, int $actor): void;
    public function dropBook(int $id, int $tenant): void;
    public function addPage(int $id, int $book, int $tenant, int $actor): void;
    public function editPage(int $id, int $book, int $tenant, int $actor): void;
    public function dropPage(int $id, int $tenant): void;
    public function detachPage(Notebook $owner, Page $page, int $tenant, int $actor): void;
    public function removePage(Notebook $owner, Page $page, int $tenant): void;
}

/** @group security */
final class CodegenOwnedBatchPolicyTest extends TestCase
{
    private const string TENANT = 'tenantColumn="org" tenantParam="tenant"';
    private const string FIELD = '<result property="tenant" column="org"/>';
    private const string IDS = '<foreach collection="items" item="p" open="(" close=")" separator=",">#{p.id}</foreach>';

    public static function batches(): iterable
    {
        yield 'insert' => ['insertBatch', 'insert', 'INSERT INTO pages (id) VALUES
            <foreach collection="items" item="p" separator=",">(#{p.id})</foreach>'];
        yield 'update without owner update' => ['updateBatch', 'update', 'UPDATE pages SET book = 1 WHERE id IN ' . self::IDS];
        yield 'delete' => ['deleteBatch', 'delete', 'DELETE FROM pages WHERE id IN ' . self::IDS];
        yield 'orphan without owner delete' => ['deleteBatch', 'delete', 'DELETE FROM pages WHERE id IN ' . self::IDS, true];
        yield 'detach via update' => ['detachBatch', 'update', 'UPDATE pages SET book = NULL WHERE id IN ' . self::IDS];
        yield 'detach via delete' => ['detachBatch', 'delete', 'DELETE FROM pages WHERE id IN ' . self::IDS];
    }

    private static function batch(
        string $operation, string $kind, string $sql, bool $orphans = false,
        string $fields = self::FIELD, string $policy = self::TENANT,
    ): string {
        $owner = match (true) {
            $operation === 'insertBatch' => 'insert="addBook"',
            $orphans, $operation === 'updateBatch' => '',
            default => 'delete="dropBook"',
        };
        $options = $operation === 'detachBatch' ? 'deleteMode="detach"' : ($orphans ? 'orphanRemoval="true"' : '');
        return <<<XML
            <mapper namespace="Test\Integration\OwnedBatchPolicy" interface="Test\Integration\OwnedBatchPolicy\Batch" classPrefix="Books" {$policy}>
              <resultMap id="Book" type="Test\Integration\OwnedBatchPolicy\Notebook" {$owner}>
                <id property="id" column="id"/>
                <collection property="pages" resultMap="Page" columnPrefix="p_" ownership="owned"
                            batchChunk="2" {$options} {$operation}="writePages"/>
              </resultMap>
              <resultMap id="Page" type="Test\Integration\OwnedBatchPolicy\Page">
                <id property="id" column="id"/>
                {$fields}
              </resultMap>
              <insert id="addBook">INSERT INTO books (id) VALUES (#{id})</insert>
              <delete id="dropBook">DELETE FROM books WHERE id = #{id}</delete>
              <{$kind} id="writePages" applyTenantScope="false">{$sql}</{$kind}>
            </mapper>
            XML;
    }

    /** @dataProvider batches */
    public function testAnUnscopedBatchRejectsTenantMappedChildrenBeforeGeneration(
        string $operation, string $kind, string $sql, bool $orphans = false,
    ): void {
        $compiler = new MappingCompiler();
        $xml = self::batch($operation, $kind, $sql, $orphans);
        foreach (['compileXml', 'validateXml'] as $method) {
            try {
                $compiler->$method($xml);
                self::fail("{$method} accepted {$operation} on tenant-mapped pages");
            } catch (MappingException $error) {
                self::assertSame('Book', $error->definitionId);
                self::assertSame('pages', $error->definitionProperty);
                self::assertSame(5, $error->xmlLine);
                foreach ([$operation, 'writePages', 'Book.pages', 'Page', 'tenant', 'per-child'] as $detail) {
                    self::assertStringContainsString($detail, $error->description);
                }
            }
        }
    }

    public function testFinalCompositionRechecksTenantFieldAddedAfterValidation(): void
    {
        $xml = self::batch('deleteBatch', 'delete', 'DELETE FROM pages WHERE id IN ' . self::IDS, fields: '');
        $compiler = new MappingCompiler();
        $draft = (new MapperXmlParser())->parseDraft($xml);
        $compiler->validateDraft($draft);
        $draft->mapper->getResultMap('Page')->addField(new FieldMapIr(FieldMapIr::KIND_RESULT, 'tenant', 'org'));
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Book.pages');
        $compiler->compileDraft($draft);
    }

    public static function tenantFields(): iterable
    {
        yield 'qualified policy, different case' => ['<result property="account" column="ORG"/>', 'pages.org'];
        yield 'tenant parameter fallback' => ['<result property="tenant" column="read_alias"/>', 'org'];
        yield 'tenant in composite key' => ['<id property="tenant" column="org"/>', 'org'];
    }

    /** @dataProvider tenantFields */
    public function testUsesTheMapperPolicyEvenWhenTheStatementOptsOut(string $fields, string $column): void
    {
        $xml = self::batch('deleteBatch', 'delete', 'DELETE FROM pages WHERE id IN ' . self::IDS,
            fields: $fields, policy: "tenantColumn=\"{$column}\" tenantParam=\"tenant\"");
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('tenant');
        (new MappingCompiler())->compileXml($xml);
    }

    public function testOnlyTheChildsOwnWriteMapCanResolveItsReadAlias(): void
    {
        $xml = self::batch('deleteBatch', 'delete', 'DELETE FROM pages WHERE id IN ' . self::IDS,
            fields: '<result property="account" column="read_alias"/>');
        $xml = str_replace([Batch::class, '</mapper>'], [WithChildWrite::class, <<<'XML'
              <writeMap id="Physical" type="Test\Integration\OwnedBatchPolicy\Page">
                <field property="account" column="ORG"/>
                <field property="id" column="id"/>
              </writeMap>
              <update id="save" applyTenantScope="false" writeMap="Physical">
                UPDATE pages SET book = 1 WHERE id = #{page.id}
              </update>
            </mapper>
            XML], $xml);
        $compiler = new MappingCompiler();
        $compiler->compileXml($xml);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("tenant policy for 'account'");
        $compiler->compileXml(str_replace('id="Page" type=', 'id="Page" update="save" type=', $xml));
    }

    public function testChildWithScopedCrudNeedsIsolationEvenWithoutATenantProperty(): void
    {
        $xml = self::batch('deleteBatch', 'delete', 'DELETE FROM pages WHERE id IN ' . self::IDS, fields: '');
        $xml = str_replace(['id="Page" type=', '</mapper>'], [
            'id="Page" delete="dropPage" type=', '<delete id="dropPage">DELETE FROM pages WHERE id = #{id}</delete></mapper>',
        ], $xml);
        $xml = str_replace('interface="' . Batch::class . '"', '', $xml);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("'dropPage' requires tenant scope");
        (new MappingCompiler())->validateXml($xml);
    }

    public static function policyArguments(): iterable
    {
        yield 'tenant' => ['deleteBatch', 'delete', 'DELETE FROM pages WHERE id IN ' . self::IDS,
            'tenantColumn="org" tenantParam="items"', 'tenant'];
        yield 'creator' => ['insertBatch', 'insert', 'INSERT INTO pages (id) VALUES
            <foreach collection="items" item="p" separator=",">(#{p.id})</foreach>',
            'auditCreatedByColumn="author" auditActorParam="items"', 'actor'];
        yield 'editor' => ['updateBatch', 'update', 'UPDATE pages SET book = 1 WHERE id IN ' . self::IDS,
            'auditUpdatedByColumn="author" auditActorParam="items"', 'actor'];
        yield 'audited detach' => ['detachBatch', 'update', 'UPDATE pages SET book = NULL WHERE id IN ' . self::IDS,
            'auditUpdatedByColumn="author" auditActorParam="items"', 'actor'];
    }

    /** @dataProvider policyArguments */
    public function testCollectionCannotDoubleAsAPolicyArgument(
        string $operation, string $kind, string $sql, string $policy, string $role,
    ): void {
        $xml = self::batch($operation, $kind, $sql, fields: '', policy: $policy);
        $xml = str_replace(['interface="' . Batch::class . '"', 'applyTenantScope="false"'], '', $xml);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($role);
        (new MappingCompiler())->validateXml($xml);
    }

    public function testCreatorOnlyPolicyAllowsDeletesAndUpdatesThatPreserveTheCreator(): void
    {
        $policy = 'auditCreatedByColumn="pages.author" auditActorParam="actor"';
        $field = '<result property="author" column="author"/>';
        $compiler = new MappingCompiler();
        $delete = self::batch('detachBatch', 'delete', 'DELETE FROM pages WHERE id IN ' . self::IDS,
            fields: $field, policy: $policy);
        $compiler->validateXml(str_replace('interface="' . Batch::class . '"', '', $delete));
        $xml = self::batch('updateBatch', 'update', 'UPDATE pages SET book = #{items.book} WHERE id = #{items.id}',
            fields: $field, policy: $policy);
        $xml = str_replace(['interface="' . Batch::class . '"', 'id="writePages"'], ['', 'id="writePages" bulkParam="items"'], $xml);
        $compiler->compileXml($xml);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("creator column 'author'");
        $compiler->compileXml(str_replace('SET book =', 'SET AUTHOR =', $xml));
    }

    public static function creatorBatches(): iterable
    {
        foreach (['updateBatch', 'detachBatch'] as $operation) {
            yield $operation . ' with creators' => [$operation, true];
            yield $operation . ' without a creator column' => [$operation, false];
        }
    }

    /** @dataProvider creatorBatches */
    public function testCreatorPolicyAllowsSharedBatchesWithAnIdList(string $operation, bool $withCreator): void
    {
        $detach = $operation === 'detachBatch';
        $value = $detach ? 'NULL' : '1';
        $xml = self::batch($operation, 'update', "UPDATE pages SET book = {$value} WHERE id IN " . self::IDS,
            fields: $withCreator ? '<result property="author" column="author"/>' : '',
            policy: 'auditCreatedByColumn="author" auditActorParam="actor"');
        $prefix = ($withCreator ? 'Audited' : 'Shared') . ucfirst($operation) . 'Ids';
        $xml = str_replace([Batch::class, 'classPrefix="Books"'], [CreatorBatch::class, "classPrefix=\"{$prefix}\""], $xml);
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE books (id INTEGER PRIMARY KEY)');
        $db->insert('INSERT INTO books VALUES (1)');
        $db->update('CREATE TABLE pages (id INTEGER PRIMARY KEY, book INT' . ($withCreator ? ', author INT' : '') . ')');
        $initial = $detach ? 1 : 2;
        $db->insert("INSERT INTO pages (id, book) VALUES (1, {$initial}), (2, {$initial}), (3, {$initial}), (4, 2)");
        if ($withCreator) {
            $db->update('UPDATE pages SET author = 30 + id');
        }
        $mapper = self::writer($xml, $db, new SessionContext());
        $chunks = [];
        $db->setLogger(static function (string $action, string $sql, ?array $params) use (&$chunks): void {
            if ($action === 'update') {
                $chunks[] = array_values($params);
            }
        });
        $book = new Notebook();
        $book->pages = [new Page(1), new Page(2), new Page(3)];
        if ($detach) {
            $mapper->deleteGraph($book);
        } else {
            $mapper->updateGraph($book);
        }
        self::assertSame([[1, 2], [3]], $chunks);
        $rows = $db->select('SELECT * FROM pages ORDER BY id');
        self::assertSame($detach ? [null, null, null, 2] : [1, 1, 1, 2], array_column($rows, 'book'));
        self::assertSame($withCreator ? [31, 32, 33, 34] : [], array_column($rows, 'author'));
    }

    public function testCreatorAssignmentIsDetectedBeforeAnIdListEvenWithoutAMappedCreator(): void
    {
        $xml = self::batch('updateBatch', 'update', 'UPDATE pages SET AUTHOR = 1 WHERE id IN ' . self::IDS,
            fields: '', policy: 'auditCreatedByColumn="author" auditActorParam="actor"');
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("assigns the audit creator column 'author'");
        (new MappingCompiler())->validateXml(str_replace(Batch::class, CreatorBatch::class, $xml));
    }

    public function testUnknownAssignmentsCannotProveThatDetachPreservesTheCreator(): void
    {
        $xml = self::batch('detachBatch', 'update',
            'UPDATE pages SET (book, author) = (NULL, 0) WHERE id IN ' . self::IDS,
            fields: '<result property="author" column="author"/>',
            policy: 'auditCreatedByColumn="author" auditActorParam="actor"');
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("preserves the audit creator column 'author'");
        (new MappingCompiler())->validateXml(str_replace('interface="' . Batch::class . '"', '', $xml));
    }

    public function testOneScopedCaseRulesOutTheBatchInEitherOrder(): void
    {
        $cases = ['<case value="internal" resultMap="Internal"/>', '<case value="cover" resultMap="Cover"/>'];
        foreach ([$cases, array_reverse($cases)] as $order) {
            $fields = '<result property="kind" column="kind"/><discriminator column="kind" default="base">'
                . implode('', $order) . '</discriminator>';
            $xml = self::batch('updateBatch', 'update', 'UPDATE pages SET book = 1 WHERE id IN ' . self::IDS,
                fields: $fields);
            $xml = str_replace('</mapper>', <<<'XML'
                  <resultMap id="Cover" type="Test\Integration\OwnedBatchPolicy\Cover">
                    <id property="id" column="id"/>
                    <result property="kind" column="kind"/>
                  </resultMap>
                  <resultMap id="Internal" type="Test\Integration\OwnedBatchPolicy\InternalPage">
                    <id property="id" column="id"/>
                    <result property="kind" column="kind"/>
                    <result property="tenant" column="org"/>
                  </resultMap>
                </mapper>
                XML, $xml);
            $compiler = new MappingCompiler();
            $compiler->compileXml(str_replace(self::FIELD, '', $xml));
            try {
                $compiler->compileXml($xml);
                self::fail('A mapped tenant in one subtype must protect the entire batch.');
            } catch (MappingException $error) {
                self::assertStringContainsString('Internal', $error->description);
                self::assertStringContainsString('tenant', $error->description);
            }
        }
    }

    private static function individual(string $operation, string $kind, bool $orphans): string
    {
        $detach = $operation === 'detachBatch';
        $method = $kind === 'update' ? 'detachPage' : 'removePage';
        $options = $detach ? "deleteMode=\"detach\" detach=\"{$method}\"" : 'orphanRemoval="true"';
        $prefix = $detach ? ucfirst($method) : ($orphans ? 'Orphans' : 'Individual');
        $delete = $orphans ? '' : 'delete="dropBook"';
        return <<<XML
            <mapper namespace="Test\Integration\OwnedBatchPolicy" interface="Test\Integration\OwnedBatchPolicy\Individual"
                    classPrefix="{$prefix}" tenantColumn="org" tenantParam="tenant" auditUpdatedByColumn="author" auditActorParam="actor">
              <resultMap id="Book" type="Test\Integration\OwnedBatchPolicy\Notebook" insert="addBook" {$delete}>
                <id property="id" column="id"/>
                <collection property="pages" resultMap="Page" columnPrefix="p_" ownership="owned" {$options}/>
              </resultMap>
              <resultMap id="Page" type="Test\Integration\OwnedBatchPolicy\Page" insert="addPage" update="editPage" delete="dropPage">
                <id property="id" column="id"/>
                <result property="tenant" column="org"/>
                <result property="author" column="author"/>
                <result property="book" column="book"/>
              </resultMap>
              <insert id="addBook">INSERT INTO books (id) VALUES (#{id})</insert>
              <delete id="dropBook">DELETE FROM books WHERE id = #{id}</delete>
              <insert id="addPage">INSERT INTO pages (id, book) VALUES (#{id}, #{book})</insert>
              <update id="editPage">UPDATE pages SET book = #{book} WHERE id = #{id}</update>
              <delete id="dropPage">DELETE FROM pages WHERE id = #{id}</delete>
              <update id="detachPage">UPDATE pages SET book = NULL WHERE book = #{owner.id} AND id = #{page.id}</update>
              <delete id="removePage">DELETE FROM pages WHERE book = #{owner.id} AND id = #{page.id}</delete>
            </mapper>
            XML;
    }

    private static function writer(string $xml, PdoClient $db, SessionContext $session): WriteGraphMapper
    {
        $compiled = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($compiled));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $db);
        return ($compiled->symbols->registry)::create($clients, $session);
    }

    /** @dataProvider batches */
    public function testDirectWriteOfSharedPagesRetainsChunksAndSkipsEmptyCollections(
        string $operation, string $kind, string $sql, bool $orphans = false,
    ): void {
        $xml = self::batch($operation, $kind, $sql, $orphans, fields: '');
        $prefix = $orphans ? 'SharedOrphans' : 'Shared' . ucfirst($operation) . ucfirst($kind);
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE books (id INT, org INT, PRIMARY KEY (org, id))');
        $db->update('CREATE TABLE pages (id INTEGER PRIMARY KEY, book INT)');
        if ($kind !== 'insert') {
            $db->insert('INSERT INTO pages VALUES (1, 2), (2, 2), (3, 2)');
        }
        $session = new SessionContext(tenant: 7);
        $mapper = self::writer(str_replace('classPrefix="Books"', "classPrefix=\"{$prefix}\"", $xml), $db, $session);
        $chunks = [];
        $db->setLogger(static function (string $action, string $query, ?array $params) use (&$chunks): void {
            if ($action !== 'select' && str_contains($query, ' pages ')) {
                $chunks[] = array_values($params);
            }
        });
        $pages = [new Page(1), new Page(2), new Page(3)];
        foreach ([1 => [], 2 => $pages] as $id => $items) {
            $book = new Notebook();
            $book->id = $id;
            $book->pages = new \NoRewindIterator(new \ArrayIterator($items));
            match (true) {
                $orphans => $mapper->removeOrphans($book, 'pages', $book->pages),
                $operation === 'insertBatch' => $mapper->insertGraph($book),
                $operation === 'updateBatch' => $mapper->updateGraph($book),
                default => $mapper->deleteGraph($book),
            };
            self::assertSame($items === [] ? [] : [[1, 2], [3]], $chunks);
        }
        $rows = $db->select('SELECT * FROM pages ORDER BY id');
        self::assertSame($kind === 'delete' ? [] : [1, 2, 3], array_column($rows, 'id'));
        if ($kind === 'update') {
            self::assertSame($operation === 'detachBatch' ? [null, null, null] : [1, 1, 1], array_column($rows, 'book'));
        }
        if ($kind === 'insert') {
            foreach ($pages as $page) {
                self::assertSame($page, $session->identityMap->get(Page::class, (string)$page->id));
                self::assertSame($mapper->snapshotEntity($page), $session->snapshotMap->get(Page::class, (string)$page->id));
            }
        }
    }

    /** @dataProvider batches */
    public function testPerChildReplacementChecksTheLastPageBeforeAnyWriteAndRetriesWithCapturedActor(
        string $operation, string $kind, string $_sql, bool $orphans = false,
    ): void {
        $db = new PdoClient(new SqliteAccess([]));
        foreach (['books', 'pages'] as $table) {
            $db->update("CREATE TABLE {$table} (id INT, org INT, book INT, author INT, PRIMARY KEY (org, id))");
        }
        $db->insert('INSERT INTO books VALUES (1, 8, NULL, 31)');
        $db->insert('INSERT INTO pages VALUES (1, 8, 1, 31), (2, 8, 1, 31), (3, 8, 1, 31)');
        if ($operation !== 'insertBatch') {
            $db->insert('INSERT INTO books VALUES (1, 7, NULL, 31)');
            $db->insert('INSERT INTO pages VALUES (1, 7, 1, 31), (2, 7, 1, 31), (3, 7, 1, 31)');
        }
        $before = $db->select('SELECT * FROM pages ORDER BY org, id');
        $books = $db->select('SELECT * FROM books ORDER BY org');
        $session = new SessionContext(tenant: 7, actor: $kind === 'delete' ? null : 42);
        $mapper = self::writer(self::individual($operation, $kind, $orphans), $db, $session);
        $registry = new MapperRegistry([Notebook::class => $mapper, Page::class => $mapper], $session);
        $work = new UnitOfWork($registry, $db->getTransactionManager());
        $log = [];
        $db->setLogger(static function (string $action, string $sql, ?array $params) use (&$log): void {
            if ($action !== 'select') {
                $log[] = [$sql, $params];
            }
        });
        $book = new Notebook();
        $pages = [new Page(1), new Page(2), new Page(3)];
        $pages[2]->tenant = 8;
        $book->pages = new \NoRewindIterator(new \ArrayIterator($pages));
        match (true) {
            $orphans => $work->removeOrphans($book, 'pages', $pages),
            $operation === 'insertBatch' => $work->add($book),
            $operation === 'updateBatch' => $work->persist($book),
            default => $work->remove($book),
        };
        $session->setActor(99);
        try {
            $work->flush(FlushOptions::withoutTransaction());
            self::fail('The last page belongs to another tenant.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('tenant', $error->getMessage());
        }
        self::assertSame([], $log);
        self::assertSame($before, $db->select('SELECT * FROM pages ORDER BY org, id'));
        self::assertSame($books, $db->select('SELECT * FROM books ORDER BY org'));
        self::assertSame(1, $work->pendingCount());

        $pages[2]->tenant = 7;
        $work->flush();
        self::assertSame(0, $work->pendingCount());
        self::assertCount($orphans || $operation === 'updateBatch' ? 3 : 4, $log);
        $writes = array_values(array_filter($log, static fn(array $entry): bool => str_contains($entry[0], ' pages ')));
        self::assertCount(3, $writes);
        foreach ($writes as $i => [$query, $params]) {
            if ($kind !== 'insert') {
                self::assertStringContainsString('AND org = :tenant', $query);
            }
            $expected = match ($operation) {
                'insertBatch' => ['id' => $i + 1, 'book' => 1],
                'updateBatch' => ['book' => 1, 'id' => $i + 1],
                'detachBatch' => ['owner__id' => 1, 'page__id' => $i + 1],
                default => ['id' => $i + 1],
            };
            $expected['tenant'] = 7;
            if ($kind !== 'delete') {
                $expected['actor'] = 42;
            }
            self::assertSame($expected, $params);
        }
        self::assertSame(array_slice($before, -3), $db->select('SELECT * FROM pages WHERE org = 8 ORDER BY id'));
        self::assertSame([end($books)], $db->select('SELECT * FROM books WHERE org = 8'));
        $mine = $db->select('SELECT * FROM pages WHERE org = 7 ORDER BY id');
        if ($kind === 'delete') {
            self::assertSame([], $mine);
        } else {
            self::assertSame([42, 42, 42], array_column($mine, 'author'));
            self::assertSame($operation === 'detachBatch' ? [null, null, null] : [1, 1, 1], array_column($mine, 'book'));
        }
    }
}
