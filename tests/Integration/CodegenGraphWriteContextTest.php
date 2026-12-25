<?php
declare(strict_types=1);

namespace Test\Integration\GraphPolicy;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\OptimisticLockException;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class Note
{
    public ?\Closure $onAudit = null;

    public function recordActor(?int $actor): void
    {
        $this->actor = $actor;
        ($this->onAudit)?->__invoke();
    }

    public function __construct(
        public int $id,
        public string $title = 'note',
        public ?int $tenant = 7,
        public ?int $actor = 99,
        public ?int $creator = 98,
        public int $version = 1,
    ) {}
}

interface Repository
{
    public function addNote(Note $note, int $tenant, int $actor): void;
    public function saveNote(Note $note, array $fields, int $tenant, int $actor): void;
    public function dropNote(int $id, int $tenant): void;
}

interface Reader
{
    public function note(int $id, int $tenant): Note;
}

interface AuditOverlap
{
    public function rename(int $id, string $title, int $tenant, int $actor): void;
}

interface UntypedAudit
{
    public function rename(int $id, string $title, int $tenant, $actor): void;
}

interface StringAudit
{
    public function rename(int $id, string $title, int $tenant, string $actor): void;
}

interface PolicyNames
{
    public function updateTitle(int $id, string $title, int $fields): void;
}

interface AliasRepository
{
    public function put(int $id, string $title, int $__scope, int $__author): void;
    public function rename(int $id, string $title, int $__scope, int $__author): void;
    public function drop(int $id, int $tenant): void;
}

/** @group security */
final class CodegenGraphWriteContextTest extends TestCase
{
    private const string XML = <<<'XML'
        <mapper namespace="Test\Integration\GraphPolicy" classPrefix="Notes" interface="Test\Integration\GraphPolicy\Repository"
                tenantColumn="org" tenantParam="tenant" auditActorParam="actor"
                auditCreatedByColumn="created_by" auditUpdatedByColumn="updated_by">
          <resultMap id="Note" type="Test\Integration\GraphPolicy\Note" insert="addNote" update="saveNote" delete="dropNote">
            <id property="id" column="id"/>
            <result property="title" column="title"/>
            <result property="version" column="version"/>
            <result property="tenant" column="org"/>
            <result property="actor" column="updated_by" writeAccess="setter" setter="recordActor"/>
            <result property="creator" column="created_by"/>
          </resultMap>
          <insert id="addNote">INSERT INTO notes (id, title, version) VALUES (#{note.id}, #{note.title}, #{note.version})</insert>
          <update id="saveNote" optimisticLock="true" versionProperty="version">
            UPDATE notes
            <set>
              <if test="fields.title">title = #{note.title},</if>
              <if test="fields.version">version = #{note.version} + 1,</if>
            </set>
            WHERE id = #{note.id} AND version = #{note.version}
          </update>
          <delete id="dropNote">DELETE FROM notes WHERE id = #{id}</delete>
        </mapper>
        XML;

    private PdoClient $db;
    private UnitOfWork $work;
    private NotesMapper $mapper;
    private SessionContext $session;
    private array $log = [];

    protected function setUp(): void
    {
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->db->update('CREATE TABLE notes (id INTEGER, title TEXT, version INTEGER, created_by INTEGER,
            updated_by INTEGER, org INTEGER, PRIMARY KEY (org, id))');
        $this->db->insert("INSERT INTO notes VALUES (1, 'other', 1, 50, 50, 8)");
        $this->db->setLogger(function ($kind, $sql, $params): void {
            if (preg_match('/^\s*(?:INSERT|DELETE|UPDATE)/i', $sql)) {
                $this->log[] = [preg_replace('/\s+/', ' ', trim($sql)), $params];
            }
        });
    }

    private function start(SessionContext $session): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $this->session = $session;
        $this->mapper = NotesRegistry::create($clients, $session);
        $registry = new MapperRegistry([Note::class => $this->mapper], $session);
        $this->work = new UnitOfWork($registry, $this->db->getTransactionManager());
    }

    private function rows(): array
    {
        return $this->db->select('SELECT * FROM notes ORDER BY org, id');
    }

    public function testEntityValuesCannotSupplyMissingContextEvenForDirectGraph(): void
    {
        $this->start(new SessionContext());
        $note = new Note(2);
        try {
            $this->mapper->insertGraph($note);
            self::fail('Missing tenant must stop a graph write.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('tenant', $error->getMessage());
        }
        self::assertSame([], $this->log);
        self::assertNull($this->session->identityMap->get(Note::class, '2'));
        self::assertNull($this->session->snapshotMap->get(Note::class, '2'));
    }

    public function testEachOperationCapturesItsActorAndOnlyUpdatesItsTenant(): void
    {
        $this->start(new SessionContext(tenant: 7, actor: 10));
        $first = new Note(1, tenant: null);
        $second = new Note(2);
        $this->work->add($first);
        $this->session->setActor(11);
        $this->work->add($second);
        $this->session->setActor(12);
        $this->work->flush();
        self::assertCount(2, $this->log);
        self::assertSame('INSERT INTO notes (id, title, version, created_by, updated_by, org) '
            . 'VALUES (:note__id, :note__title, :note__version, :actor, :actor, :tenant)', $this->log[0][0]);
        self::assertSame([
            'note__id' => 1, 'note__title' => 'note', 'note__version' => 1, 'tenant' => 7, 'actor' => 10,
        ], $this->log[0][1]);
        self::assertSame([7, 10, 10], [$first->tenant, $first->creator, $first->actor]);
        self::assertSame([7, 11, 11], [$second->tenant, $second->creator, $second->actor]);
        self::assertSame($first, $this->session->identityMap->get(Note::class, '1'));
        self::assertSame($this->mapper->snapshotNote($first), $this->session->snapshotMap->get(Note::class, '1'));

        $first->title = 'full';
        $this->work->persist($first);
        $this->session->setActor(13);
        $second->title = 'partial';
        $this->work->markDirty($second, ['title']);
        $this->session->setActor(14);
        $this->work->markDirty($second, ['title']);
        $this->work->flush();
        self::assertCount(4, $this->log);
        self::assertStringContainsString('updated_by = :actor', $this->log[3][0]);
        self::assertStringContainsString('org = :tenant', $this->log[3][0]);
        self::assertSame(13, $this->log[3][1]['actor']);
        self::assertSame(7, $this->log[3][1]['tenant']);
        self::assertSame([12, 13], [$first->actor, $second->actor]);
        self::assertSame([2, 2], [$first->version, $second->version]);
        self::assertSame($this->mapper->snapshotNote($second), $this->session->snapshotMap->get(Note::class, '2'));

        $first->title = 'automatic';
        $this->work->flush(FlushOptions::fastSingleStatement());
        $this->work->flush();
        self::assertCount(5, $this->log);
        self::assertSame([10, 14, 3], [$first->creator, $first->actor, $first->version]);
        self::assertSame([
            ['id' => 1, 'title' => 'automatic', 'version' => 3, 'created_by' => 10, 'updated_by' => 14, 'org' => 7],
            ['id' => 2, 'title' => 'partial', 'version' => 2, 'created_by' => 11, 'updated_by' => 13, 'org' => 7],
            ['id' => 1, 'title' => 'other', 'version' => 1, 'created_by' => 50, 'updated_by' => 50, 'org' => 8],
        ], $this->rows());

        $this->session->setActor(null);
        $this->work->remove($first);
        $this->work->flush();
        self::assertCount(6, $this->log);
        self::assertSame(['id' => 1, 'tenant' => 7], $this->log[5][1]);
        self::assertNull($this->session->identityMap->get(Note::class, '1'));
        self::assertNull($this->session->snapshotMap->get(Note::class, '1'));
        self::assertSame(['partial', 'other'], array_column($this->rows(), 'title'));
    }

    public function testMismatchedTenantRejectsTheWholeQueueBeforeDmlEvenWithoutATransaction(): void
    {
        $this->start(new SessionContext(tenant: 7, actor: 1));
        $this->work->add(new Note(2));
        $wrong = new Note(1, tenant: 8);
        $this->work->remove($wrong);
        try {
            $this->work->flush(FlushOptions::withoutTransaction());
            self::fail('Mismatched organization was accepted');
        } catch (\LogicException $error) {
            self::assertStringContainsString('tenant', $error->getMessage());
        }
        self::assertCount(0, $this->log);
        self::assertSame(2, $this->work->pendingCount());
        $wrong->tenant = 7;
        $this->session->setActor(5);
        $this->work->flush();
        self::assertSame([1, 50], array_column($this->rows(), 'updated_by'));
    }

    public function testMissingActorIsNotFilledFromALaterSessionValue(): void
    {
        $this->start(new SessionContext(tenant: 7, actor: 0));
        $this->work->add(new Note(2));
        $this->session->setActor(null);
        $this->work->add(new Note(3));
        $this->session->setActor(6);
        try {
            $this->work->flush();
            self::fail('Missing actor was accepted.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('actor', $error->getMessage());
        }
        self::assertSame([], $this->log);
        self::assertSame(2, $this->work->pendingCount());
    }

    public function testRollbackRestoresFieldsAndRetainsBothExplicitAndDetectedAuthors(): void
    {
        $this->start(new SessionContext(tenant: 7, actor: 1));
        $first = new Note(1);
        $second = new Note(2);
        $this->mapper->insertGraph($first);
        $this->mapper->insertGraph($second);
        $snapshot = $this->session->snapshotMap->get(Note::class, '1');
        $this->session->setActor(2);
        $first->title = 'queued';
        $this->work->markDirty($first, ['title']);
        $this->session->setActor(3);
        $second->title = 'auto';
        $second->version = 5;
        try {
            $this->work->flush();
            self::fail('Expected a version conflict.');
        } catch (OptimisticLockException) {
            self::assertSame(2, $this->work->pendingCount());
            self::assertSame([1, 1], [$first->actor, $first->version]);
            self::assertSame($snapshot, $this->session->snapshotMap->get(Note::class, '1'));
            self::assertSame(['note', 'note', 'other'], array_column($this->rows(), 'title'));
        }
        $second->version = 1;
        $this->session->setActor(4);
        $this->work->flush();
        $this->work->flush();
        self::assertSame([2, 3], [$first->actor, $second->actor]);
        self::assertSame([2, 3, 50], array_column($this->rows(), 'updated_by'));
        self::assertSame([1, 1, 2, 3, 2, 3], array_column(array_column($this->log, 1), 'actor'));
        self::assertSame($this->mapper->snapshotNote($first), $this->session->snapshotMap->get(Note::class, '1'));
    }

    public function testPolicyFieldsCannotBeSelectedForUpdate(): void
    {
        $this->start(new SessionContext(tenant: 7, actor: 1));
        $note = new Note(2);
        $this->mapper->insertGraph($note);
        self::assertSame([], $this->mapper->updateGraph($note, ['tenant' => true, 'actor' => true]));
        self::assertCount(1, $this->log);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unknown update fields');
        $this->work->markDirty($note, ['tenant']);
    }

    public function testGraphDoesNotAcceptAMaskThatWritesTenant(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('fields.tenant');
        (new MappingCompiler())->compileXml(str_replace(
            '<set>', '<set><if test="fields.tenant">org = #{note.tenant},</if>', self::XML
        ));
    }

    public function testAutomaticTransactionRetryRetainsTheFirstAuthorAndRestoresUnassignedValues(): void
    {
        $this->start(new SessionContext(tenant: 7, actor: 0));
        $note = new Note(1, tenant: null);
        $calls = 0;
        $note->onAudit = function () use (&$calls): void {
            if (++$calls === 1) {
                $this->session->setActor(8);
                throw new \RuntimeException('Transient failure', 40001);
            }
        };
        $this->work->add($note);
        $this->work->flush();
        self::assertSame(1, $this->work->retryStats()['lastFlushRetries']);
        self::assertCount(2, $this->log);
        self::assertSame($this->log[0], $this->log[1]);
        self::assertSame([0, 50], array_column($this->rows(), 'created_by'));
        self::assertSame([7, 0, 0], [$note->tenant, $note->creator, $note->actor]);
        self::assertSame($this->mapper->snapshotNote($note), $this->session->snapshotMap->get(Note::class, '1'));
    }

    public function testInsertRollbackRestoresPolicyFieldsAndDropsManagedState(): void
    {
        $this->start(new SessionContext(tenant: 7, actor: 12));
        $note = new Note(2, tenant: null);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $this->mapper->insertNoteGraph($note);
        self::assertSame([7, 12, 12], [$note->tenant, $note->creator, $note->actor]);
        $tx->rollBack();
        self::assertSame([null, 98, 99], [$note->tenant, $note->creator, $note->actor]);
        self::assertNull($this->session->identityMap->get(Note::class, '2'));
        self::assertNull($this->session->snapshotMap->get(Note::class, '2'));
        self::assertCount(1, $this->rows());
    }

    public function testRenamedBindingsWithoutMatchingPropertiesAndUpsert(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Integration\GraphPolicy" classPrefix="Aliases" interface="Test\Integration\GraphPolicy\AliasRepository"
                    tenantColumn="org" tenantParam="__scope" auditActorParam="__author"
                    auditCreatedByColumn="created_by" auditUpdatedByColumn="updated_by">
              <resultMap id="Note" type="Test\Integration\GraphPolicy\Note" insert="put" update="rename" delete="drop">
                <id property="id" column="id"/>
                <result property="title" column="title"/>
                <result property="tenant" column="org"/>
                <result property="actor" column="updated_by"/>
              </resultMap>
              <insert id="put" upsert="pg" upsertConflict="org,id" upsertUpdate="title,updated_by">
                INSERT INTO notes (id, title, version) VALUES (#{id}, #{title}, 1)
              </insert>
              <update id="rename">UPDATE notes SET title = #{title} WHERE id = #{id}</update>
              <delete id="drop" applyTenantScope="false">DELETE FROM notes WHERE id = #{id} AND org = #{tenant}</delete>
            </mapper>
            XML;
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $session = new SessionContext(tenant: 7, actor: 20);
        $mapper = AliasesRegistry::create($clients, $session);
        $work = new UnitOfWork(new MapperRegistry([Note::class => $mapper], $session), $this->db->getTransactionManager());
        $note = new Note(1);
        $work->add($note);
        $session->setActor(21);
        $work->flush();
        $note->title = 'conflict';
        $mapper->insertGraph($note);
        self::assertSame(['conflict', 'other'], array_column($this->rows(), 'title'));
        self::assertSame([20, 50], array_column($this->rows(), 'created_by'));
        self::assertSame([21, 50], array_column($this->rows(), 'updated_by'));
        self::assertSame(7, $this->log[0][1]['p__scope']);
        self::assertSame(20, $this->log[0][1]['p__author']);
        self::assertNull($session->snapshotMap->get(Note::class, '1'));
        self::assertNull($session->identityMap->get(Note::class, '1'));
        $session->setActor(22);
        $note->title = 'renamed';
        $mapper->updateGraph($note);
        self::assertSame(22, $note->actor);
        self::assertSame(22, $session->snapshotMap->get(Note::class, '1')['actor']);
        self::assertSame([22, 50], array_column($this->rows(), 'updated_by'));
        self::assertSame(['title' => true], $mapper->updateFieldsAllowlist($note));
        $missing = new Note(3);
        try {
            $mapper->updateGraph($missing);
            self::fail('A scoped update without a matching row cannot confirm an actor.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Expected one row', $error->getMessage());
        }
        self::assertSame(99, $missing->actor);
        self::assertNull($session->snapshotMap->get(Note::class, '3'));
        $session->setActor(null);
        $mapper->deleteGraph(new Note(1, tenant: 8));
        self::assertSame(['renamed'], array_column($this->rows(), 'title'));
        self::assertCount(5, $this->log);
    }

    public function testIgnoredInsertDoesNotAssignActorOrPublishAnIdentity(): void
    {
        $this->start(new SessionContext(tenant: 7, actor: 1));
        $this->db->update('CREATE TRIGGER skip_insert BEFORE INSERT ON notes BEGIN SELECT RAISE(IGNORE); END');
        $note = new Note(1);
        $this->work->add($note);
        try {
            $this->work->flush();
            self::fail('No row was inserted.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Expected one row', $error->getMessage());
        }
        self::assertSame(1, $this->work->pendingCount());
        self::assertSame(99, $note->actor);
        self::assertNull($this->session->identityMap->get(Note::class, '1'));
        self::assertNull($this->session->snapshotMap->get(Note::class, '1'));
        self::assertCount(1, $this->rows());
    }

    public function testPersistAllValidatesTheLastChunkBeforeWritingAndCapturesEachYield(): void
    {
        $this->start(new SessionContext(tenant: 7, actor: 1));
        $a = new Note(1);
        $b = new Note(2);
        $this->mapper->insertGraph($a);
        $this->mapper->insertGraph($b);
        $this->log = [];
        $a->title = 'a';
        $b->title = 'b';
        $b->tenant = 8;
        try {
            $this->work->persistAll([$a, $b], flushEvery: 1);
            self::fail('Invalid last chunk');
        } catch (\LogicException $error) {
            self::assertStringContainsString('tenant', $error->getMessage());
        }
        self::assertSame([], $this->log);
        self::assertSame(0, $this->work->pendingCount());
        $b->tenant = 7;
        $items = (function () use ($a, $b) {
            $this->session->setActor(2);
            yield $a;
            $this->session->setActor(3);
            yield $b;
            $this->session->setActor(4);
        })();
        self::assertSame(2, $this->work->persistAll($items, flushEvery: 1));
        self::assertSame([2, 3, 50], array_column($this->rows(), 'updated_by'));
        self::assertSame([2, 3], array_column(array_column($this->log, 1), 'actor'));
        $this->work->flush();
        self::assertCount(2, $this->log);
    }

    public function testCustomBulkCallbackHasItsOwnSqlContract(): void
    {
        $this->start(new SessionContext());
        $a = new Note(2);
        $this->work->persistAll([$a], function (array $items): void {
            $this->db->insert('INSERT INTO notes VALUES (2, :title, 1, 98, 99, 7)', ['title' => $items[0]->title]);
        }, bulkThreshold: 1);
        self::assertSame([99, 50], array_column($this->rows(), 'updated_by'));
        self::assertCount(1, $this->log);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('tenant');
        $this->work->persistAll([$a], fn(array $items) => $this->mapper->updateGraph($items[0]), bulkThreshold: 1);
    }

    private const string AUDIT = <<<'XML'
        <mapper namespace="Test\Integration\GraphPolicy" classPrefix="Checked"
                interface="Test\Integration\GraphPolicy\UntypedAudit"
                tenantColumn="notes.org" tenantParam="tenant" auditUpdatedByColumn="updated_by" auditActorParam="actor">
          <resultMap id="Note" type="Test\Integration\GraphPolicy\Note" update="rename">
            <id property="id" column="id"/>
            <result property="title" column="title"/>
            <result property="actor" column="updated_by" writeAccess="setter" setter="recordActor"/>
          </resultMap>
          <update id="rename">UPDATE notes SET title = #{title} WHERE id = #{id}</update>
        </mapper>
        XML;

    public function testUntypedActorMustMatchTheDestinationBeforeDml(): void
    {
        GeneratedClasses::load((new StubGenerator())->generate((new MappingCompiler())->compileXml(self::AUDIT)));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $session = new SessionContext(tenant: 8, actor: 'text');
        $mapper = CheckedRegistry::create($clients, $session);
        $note = new Note(1);
        try {
            $mapper->updateGraph($note);
            self::fail('The setter requires an integer.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('actor', $error->getMessage());
        }
        self::assertSame([], $this->log);
        $session->setActor(17);
        $mapper->updateGraph($note);
        self::assertSame(17, $this->rows()[0]['updated_by']);
        self::assertSame(17, $note->actor);
    }

    public function testImpossibleAuditAssignmentFailsWhenCompilingTheGraph(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("policy field 'actor'");
        (new MappingCompiler())->compileXml(str_replace('UntypedAudit', 'StringAudit', self::AUDIT));
    }

    public function testDistinctPolicyColumnsCannotShareTheSameMappedProperty(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('both tenant and audit');
        (new MappingCompiler())->compileXml(str_replace(
            'property="actor" column="updated_by" writeAccess="setter" setter="recordActor"',
            'property="tenant" column="updated_by"',
            self::AUDIT,
        ));
    }

    public function testUpdateCannotUseTheTenantPredicateAsAnAuditTarget(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Duplicate policy column');
        (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration\GraphPolicy" classPrefix="Ambiguous"
                    interface="Test\Integration\GraphPolicy\AuditOverlap"
                    tenantColumn="notes.org" tenantParam="tenant" auditUpdatedByColumn="ORG" auditActorParam="actor">
              <resultMap id="Note" type="Test\Integration\GraphPolicy\Note" update="rename">
                <id property="id" column="id"/>
                <result property="title" column="title"/>
                <result property="tenant" column="org"/>
              </resultMap>
              <update id="rename">UPDATE notes SET title = #{title} WHERE id = #{id}</update>
            </mapper>
            XML);
    }

    public function testTenantInACompositeKeyMustBeAssignedBeforeTheInsert(): void
    {
        $xml = str_replace(
            ['classPrefix="Notes"', '<result property="tenant" column="org"/>', '<id property="id" column="id"/>'],
            ['classPrefix="Composite"', '', '<id property="id" column="id"/><id property="tenant" column="org"/>'],
            self::XML,
        );
        GeneratedClasses::load((new StubGenerator())->generate((new MappingCompiler())->compileXml($xml)));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $mapper = CompositeRegistry::create($clients, new SessionContext(tenant: 7, actor: 15));
        $note = new Note(2, tenant: null);
        try {
            $mapper->insertGraph($note);
            self::fail('Tenant is part of the assigned identity.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('tenant', $error->getMessage());
        }
        self::assertSame([], $this->log);
        $note->tenant = 7;
        $mapper->insertGraph($note);
        self::assertCount(1, $this->log);
        self::assertSame([7, 15], [$note->tenant, $note->actor]);
    }

    public function testAFieldBranchCannotAssignTheTenantColumnUnderADifferentName(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('tenant column');
        (new MappingCompiler())->compileXml(str_replace(
            'title = #{note.title},', 'title = #{note.title}, org = #{note.id},', self::XML
        ));
    }

    public function testPolicyNamedFieldsIsAScalarAndNotAMask(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Integration\GraphPolicy" classPrefix="Named" interface="Test\Integration\GraphPolicy\PolicyNames"
                    tenantColumn="org" tenantParam="fields">
              <resultMap id="Note" type="Test\Integration\GraphPolicy\Note" update="updateTitle">
                <id property="id" column="id"/>
                <result property="title" column="title"/>
              </resultMap>
              <update id="updateTitle">UPDATE notes SET title = #{title} WHERE id = #{id}</update>
            </mapper>
            XML;
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $session = new SessionContext(tenant: 8);
        $mapper = NamedRegistry::create($clients, $session);
        $note = new Note(1, 'changed');
        self::assertFalse($mapper->supportsFieldUpdate($note));
        $mapper->updateGraph($note);
        self::assertSame('changed', $this->rows()[0]['title']);
        self::assertSame(8, $this->log[0][1]['fields']);
    }

    public function testFullUpdateOfAPartialReadDoesNotRequirePolicyOutputsAsInput(): void
    {
        $this->start(new SessionContext(tenant: 7, actor: 22));
        $this->db->insert("INSERT INTO notes VALUES (2, 'old', 1, 9, 10, 7)");
        $xml = <<<'XML'
            <mapper namespace="Test\Integration\GraphPolicy" classPrefix="Narrow" interface="Test\Integration\GraphPolicy\Reader"
                    tenantColumn="org" tenantParam="tenant">
              <resultMap id="Note" type="Test\Integration\GraphPolicy\Note">
                <id property="id" column="id"/>
                <result property="title" column="title"/>
                <result property="version" column="version"/>
                <result property="creator" column="created_by"/>
              </resultMap>
              <select id="note" resultMap="Note">SELECT id, title, version, created_by FROM notes WHERE id = #{id}</select>
            </mapper>
            XML;
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $note = NarrowRegistry::create($clients, $this->session)->note(2, 7);
        $note->title = 'full';
        $this->log = [];
        $this->work->persist($note);
        $this->work->flush();
        $this->work->flush();
        self::assertSame([7, 9, 22], [$note->tenant, $note->creator, $note->actor]);
        self::assertSame($this->mapper->snapshotEntity($note), $this->session->snapshotMap->get(Note::class, '2'));
        self::assertSame([22, 50], array_column($this->rows(), 'updated_by'));
        self::assertCount(1, $this->log);
    }

    public function testExplicitMethodKeepsTheArgumentsOfItsCaller(): void
    {
        $this->start(new SessionContext());
        $note = new Note(2);
        (new NotesRepository($this->mapper))->addNote($note, 8, 11);
        $row = $this->rows()[1];
        self::assertSame([8, 11, 11], [$row['org'], $row['created_by'], $row['updated_by']]);
        self::assertSame([7, 99], [$note->tenant, $note->actor]);
        self::assertCount(1, $this->log);
    }
}
