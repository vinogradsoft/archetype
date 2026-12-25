<?php
declare(strict_types=1);

namespace Test\Integration\FullUpdatePolicy;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Update;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\FullUpdatePredicate;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class Document
{
    public int $id;
    public string $title;
    public int $org;
    public int $creator;
    public int $editor;
    public array $ids = [];
}

interface Writer
{
    public function save(Document $doc): void;
}

interface AttributeWriter
{
    #[Update('UPDATE docs SET title = #{doc.title}, created_by = #{doc.creator} WHERE id = #{doc.id}')]
    public function save(Document $doc): void;
}

interface Scoped
{
    public function save(Document $doc, int $tenant): void;
}

interface Audited
{
    public function save(Document $doc, int $actor): void;
}

interface ScopedAudit
{
    public function save(Document $doc, int $tenant, int $actor): void;
}

interface ScopedList
{
    public function save(Document $doc, array $ids, int $tenant): void;
}

interface Documents extends ScopedAudit
{
    public function find(int $id, int $tenant): Document;
    public function correctCreator(int $id, int $creator, int $tenant, int $actor): void;
}

interface CreatorOnly extends Writer
{
    public function find(int $id): Document;
}

interface Chain extends Writer
{
    public function patch(Document $doc, array $fields): void;
}

final class Folder
{
    public int $id;
    public array $documents = [];
}

interface Folders
{
    public function drop(int $id): void;
    public function detach(Folder $folder, Document $doc): void;
}

/** @group security */
final class CodegenFullUpdatePolicyTest extends TestCase
{
    private const string TENANT = 'tenantColumn="docs.org" tenantParam="tenant"';
    private const string CREATOR = 'auditActorParam="actor" auditCreatedByColumn="docs.created_by"';
    private const string EDITOR = 'auditActorParam="actor" auditUpdatedByColumn="docs.updated_by"';
    private const string AUTHORS = self::CREATOR . ' auditUpdatedByColumn="docs.updated_by"';
    private const string SAVE = 'UPDATE docs SET title = #{doc.title} WHERE id = #{doc.id}';

    private static function xml(string $interface, string $policy, string $sql = self::SAVE, string $options = ''): string
    {
        return <<<XML
            <mapper namespace="Test\\Integration\\FullUpdatePolicy" interface="{$interface}" {$policy}>
              <resultMap id="Doc" type="Test\\Integration\\FullUpdatePolicy\\Document" update="save">
                <id property="id" column="id"/>
                <result property="title" column="title"/>
                <result property="org" column="org"/>
                <result property="creator" column="created_by"/>
                <result property="editor" column="updated_by"/>
              </resultMap>
              <update id="save" {$options}>{$sql}</update>
            </mapper>
            XML;
    }

    private function assertRejected(
        string $xml, string $target, string $id = 'save', ?SqlDialect $dialect = null, bool $unknown = false,
    ): void {
        try {
            (new MappingCompiler())->compileXml($xml, dialect: $dialect);
            self::fail("Accepted a graph update with an unsafe SET in '{$id}'");
        } catch (MappingException $error) {
            self::assertSame($id, $error->statementId);
            self::assertSame(substr_count($xml, "\n", 0, strpos($xml, '<update id="' . $id . '"')) + 1, $error->xmlLine);
            $message = "Cannot confirm a stable {$target} for graph '{$id}'";
            self::assertSame($unknown ? $message . '. Cannot determine SET targets' : $message, $error->description);
        }
    }

    public static function protectedColumns(): iterable
    {
        yield 'tenant only' => [Scoped::class, self::TENANT, 'tenant', 'org'];
        yield 'creator without an actor argument' => [Writer::class, self::CREATOR, 'audit', 'created_by'];
        yield 'editor only' => [Audited::class, self::EDITOR, 'audit', 'updated_by'];
        foreach (['created_by', 'updated_by'] as $column) {
            yield "both authors, {$column}" => [Audited::class, self::AUTHORS, 'audit', $column];
            yield "scoped authors, {$column}" => [ScopedAudit::class, self::TENANT . ' ' . self::AUTHORS, 'audit', $column];
        }
        yield 'tenant with both authors' => [ScopedAudit::class, self::TENANT . ' ' . self::AUTHORS, 'tenant', 'org'];
    }

    /** @dataProvider protectedColumns */
    public function testOnlyThePolicyCanWriteProtectedColumns(string $interface, string $policy, string $role, string $column): void
    {
        $valid = (new MappingCompiler())->compileXml(self::xml($interface, $policy));
        self::assertNull($valid->writes->operations['Doc']->update->steps[0]->mask);
        $target = '"' . strtoupper($column) . '"';
        foreach ([
            "SET title = #{doc.title}, {$target} = #{doc.editor}",
            '<set>title = #{doc.title}, <if test="doc.id">' . $target . ' = 1,</if></set>',
            '<choose><when test="doc.id">SET title = #{doc.title}</when>'
                . '<otherwise>SET ' . $target . ' = COALESCE(#{doc.creator}, 1)</otherwise></choose>',
        ] as $set) {
            $xml = self::xml($interface, $policy, "UPDATE docs {$set} WHERE id = #{doc.id}");
            $this->assertRejected($xml, "{$role} column '{$column}'");
        }
    }

    public function testHybridAndComposedUpdatesAreCheckedAtPlanningTime(): void
    {
        $xml = self::xml(AttributeWriter::class, self::CREATOR);
        $xml = substr($xml, 0, strpos($xml, '<update')) . '</mapper>';
        $compiler = new MappingCompiler();
        $draft = (new MapperXmlParser())->parseDraft($xml);
        (new AttributeParser())->collectInto($draft, AttributeWriter::class);
        $compiler->validateDraft($draft);
        foreach ([
            fn() => $compiler->compileDraft($draft),
            fn() => $compiler->compileXml($xml, AttributeWriter::class, hybrid: new Mapper(__NAMESPACE__)),
        ] as $compile) {
            try {
                $compile();
                self::fail('Accepted a manual creator assignment in an attribute');
            } catch (MappingException $error) {
                self::assertSame('save', $error->statementId);
                self::assertSame(
                    AttributeWriter::class . "::save() Cannot confirm a stable audit column 'created_by' for graph 'save'",
                    $error->description,
                );
            }
        }
    }

    public function testTenantOptOutIsLocalAndKeepsTheAuthorsProtected(): void
    {
        $options = 'applyTenantScope="false"';
        $policy = self::TENANT . ' ' . self::CREATOR;
        $sql = 'UPDATE docs SET org = #{doc.org} WHERE id = #{doc.id}';
        $mapping = (new MappingCompiler())->compileXml(self::xml(Writer::class, $policy, $sql, $options));
        self::assertArrayHasKey('org', $mapping->writes->operations['Doc']->fields->allowlist);
        self::assertFalse($mapping->writes->graph->contextual);
        $xml = self::xml(Writer::class, $policy, str_replace('org =', 'created_by =', $sql), $options);
        $this->assertRejected($xml, "audit column 'created_by'");
        $editor = 'UPDATE docs SET updated_by = #{actor} WHERE id = #{doc.id}';
        $xml = self::xml(Audited::class, self::TENANT . ' ' . self::EDITOR, $editor, $options);
        $this->assertRejected($xml, "audit column 'updated_by'");
    }

    public function testOnlyAnActiveTenantOrAuthorPolicyRequiresKnownTargets(): void
    {
        $sql = 'UPDATE docs SET (title, created_by) = (#{doc.title}, #{doc.creator}) WHERE id = #{doc.id}';
        $compiler = new MappingCompiler();
        foreach ([['', ''], [self::TENANT, 'applyTenantScope="false"']] as [$policy, $options]) {
            $plan = $compiler->compileXml(self::xml(Writer::class, $policy, $sql, $options));
            self::assertNotNull($plan->writes->operations['Doc']->update);
        }
        $this->assertRejected(self::xml(Writer::class, self::CREATOR, $sql), "audit column 'created_by'", unknown: true);
        $this->assertRejected(self::xml(Audited::class, self::EDITOR, $sql), "audit column 'updated_by'", unknown: true);
        $this->assertRejected(self::xml(Scoped::class, self::TENANT, $sql), "tenant column 'org'", unknown: true);
        $dynamic = 'UPDATE docs SET ${doc.title} = #{doc.title} WHERE id = #{doc.id}';
        $this->assertRejected(
            self::xml(Scoped::class, self::TENANT, $dynamic, 'textSubstitution="identifier"'),
            "tenant column 'org'", unknown: true,
        );
    }

    public static function predicates(): iterable
    {
        yield 'identifier auto' => [false, false];
        yield 'identifier fixed' => [true, false];
        yield 'foreach open auto' => [false, true];
        yield 'foreach open fixed' => [true, true];
    }

    /**
     * @dataProvider predicates
     * @requires extension pdo_sqlite
     */
    public function testDynamicPredicateMatchesTheLiteralWhere(bool $fixed, bool $list): void
    {
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => new PdoClient(new SqliteAccess([])));
        FullUpdatePredicate::check($clients, $fixed, $list);
    }

    public function testAPlaceholderInThePredicateStillRequiresAStableSet(): void
    {
        $sql = 'UPDATE docs SET title = #{doc.title} WHERE ${doc.title} = #{doc.id}';
        $this->assertRejected(
            self::xml(Scoped::class, self::TENANT, $sql, 'textSubstitution="raw"'),
            "tenant column 'org'", unknown: true,
        );
        $this->assertRejected(
            self::xml(Writer::class, self::CREATOR, str_replace('SET title', 'SET created_by', $sql), 'textSubstitution="identifier"'),
            "audit column 'created_by'",
        );
    }

    public function testTheLoopMustFollowTheOuterWhere(): void
    {
        $loop = '<foreach collection="ids" item="key" separator=",">#{key}</foreach>';
        $xml = static fn(string $sql) => str_replace(
            '</resultMap>', '<result property="ids" column="ids"/></resultMap>',
            self::xml(ScopedList::class, self::TENANT, $sql),
        );
        $valid = "UPDATE docs SET title = #{doc.title} WHERE id IN ({$loop}); /* end */";
        $compiler = new MappingCompiler();
        foreach ([null, ...SqlDialect::cases()] as $dialect) {
            self::assertNotNull($compiler->compileXml($xml($valid), dialect: $dialect)->writes->operations['Doc']->update);
        }
        $this->assertRejected($xml(str_replace(' WHERE', ', org = #{doc.editor} WHERE', $valid)), "tenant column 'org'");
        $this->assertRejected(
            $xml('UPDATE docs SET title = #{doc.title} '
                . '<foreach collection="ids" item="key">, org = #{doc.editor}</foreach> WHERE id = #{doc.id}'),
            "tenant column 'org'", unknown: true,
        );
        $predicate = 'UPDATE docs SET title = #{doc.title} '
            . '<foreach collection="ids" item="key" open="WHERE id IN (" separator="," close=")" empty="error">#{key}</foreach>';
        foreach ([
            str_replace('open="WHERE', 'open=", org = 1 WHERE', $predicate),
            str_replace('empty="error"', 'empty=", org = 1 WHERE id = 2"', $predicate),
        ] as $sql) {
            $this->assertRejected($xml($sql), "tenant column 'org'");
        }
    }

    public function testQualifiedTargetsUseTheFixedDialectAndIgnoreComments(): void
    {
        $sql = <<<'SQL'
            UPDATE docs AS d SET d.`title` = #{doc.title} /* created_by */ # WHERE created_by = 1
            WHERE d.id = #{doc.id}
            SQL;
        $xml = self::xml(Writer::class, self::CREATOR, $sql);
        $this->assertRejected($xml, "audit column 'created_by'", unknown: true);
        foreach ([SqlDialect::MySql, SqlDialect::MariaDb] as $dialect) {
            $mapping = (new MappingCompiler())->compileXml($xml, dialect: $dialect);
            self::assertNotNull($mapping->writes->operations['Doc']->update);
            $this->assertRejected(
                str_replace('`title`', '`CREATED_BY`', $xml), "audit column 'created_by'", dialect: $dialect,
            );
        }
    }

    public function testEachStepOfAMixedChainChecksItsOwnSet(): void
    {
        $xml = str_replace(
            ['update="save"', '</mapper>'],
            ['update="patch,save"', <<<'XML'
              <update id="patch">
                UPDATE docs <set><if test="fields.title">title = #{doc.title},</if></set> WHERE id = #{doc.id}
              </update>
            </mapper>
            XML],
            self::xml(Chain::class, self::CREATOR),
        );
        $plan = (new MappingCompiler())->compileXml($xml)->writes->operations['Doc'];
        self::assertSame(['patch', 'save'], array_column($plan->update->steps, 'statementId'));
        $this->assertRejected(str_replace('SET title =', 'SET created_by =', $xml), "audit column 'created_by'");
        $this->assertRejected(str_replace('>title =', '>created_by =', $xml), "audit column 'created_by' in fields.title", 'patch');
    }

    public function testRelationUpdateWithoutContextStillPreservesTheCreator(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Integration\FullUpdatePolicy" interface="Test\Integration\FullUpdatePolicy\Folders"
                    auditActorParam="actor" auditCreatedByColumn="created_by">
              <resultMap id="Folder" type="Test\Integration\FullUpdatePolicy\Folder" delete="drop">
                <id property="id" column="id"/>
                <collection property="documents" resultMap="Doc" columnPrefix="d_" ownership="owned"
                            deleteMode="detach" detach="detach"/>
              </resultMap>
              <resultMap id="Doc" type="Test\Integration\FullUpdatePolicy\Document">
                <id property="id" column="id"/>
              </resultMap>
              <delete id="drop">DELETE FROM folders WHERE id = #{id}</delete>
              <update id="detach">UPDATE docs SET folder = NULL WHERE folder = #{folder.id} AND id = #{doc.id}</update>
            </mapper>
            XML;
        self::assertFalse((new MappingCompiler())->compileXml($xml)->writes->graph->contextual);
        $this->assertRejected(str_replace('folder = NULL', 'created_by = NULL', $xml), "audit column 'created_by'", 'detach');
    }

    private static function database(): ClientRegistry
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE docs (id INT, title TEXT, org INT, created_by INT, updated_by INT, PRIMARY KEY (org, id))');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        return $clients;
    }

    /** @requires extension pdo_sqlite */
    public function testCreatorIsCheckedBeforePlanningTheSingleRowUpdate(): void
    {
        $xml = str_replace(
            '</mapper>', '<select id="find" resultMap="Doc">SELECT * FROM docs WHERE id = #{id}</select></mapper>',
            self::xml(CreatorOnly::class, self::CREATOR . ' classPrefix="Single"'),
        );
        $mapping = (new MappingCompiler())->compileXml($xml);
        self::assertNotNull($mapping->writes->operations['Doc']->update->singleRow);
        $this->assertRejected(str_replace('title = #{doc.title}', 'created_by = #{doc.creator}', $xml), "audit column 'created_by'");

        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = self::database();
        $db = $clients->get('default');
        $db->insert("INSERT INTO docs VALUES (1, 'first', 7, 11, 12)");
        $session = new SessionContext();
        $mapper = SingleRegistry::create($clients, $session);
        $doc = $mapper->find(1);
        $doc->title = 'edited';
        $mapper->updateGraph($doc);
        self::assertSame(['edited', 11], [$doc->title, $doc->creator]);
        self::assertSame([['title' => 'edited', 'created_by' => 11]], $db->select('SELECT title, created_by FROM docs'));
        self::assertSame($mapper->snapshotEntity($doc), $session->snapshotMap->get(Document::class, '1'));
    }

    /** @requires extension pdo_sqlite */
    public function testFullGraphAndFlushUseTheCapturedActorAndPreserveTheCreator(): void
    {
        $sql = 'UPDATE docs SET title = #{doc.title} '
            . '<where>id = #{doc.id}<if test="doc.creator"> AND created_by = #{doc.creator}</if></where>';
        $xml = str_replace('</mapper>', <<<'XML'
              <select id="find" resultMap="Doc">SELECT * FROM docs WHERE id = #{id}</select>
              <update id="correctCreator">UPDATE docs SET created_by = #{creator} WHERE id = #{id}</update>
            </mapper>
            XML, self::xml(Documents::class, self::TENANT . ' ' . self::AUTHORS, $sql));
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = self::database();
        $db = $clients->get('default');
        $db->insert("INSERT INTO docs VALUES (1, 'first', 7, 11, 12), (1, 'other', 8, 21, 22)");
        $session = new SessionContext(tenant: 7, actor: 13);
        $mapper = FullUpdatePolicyRegistry::create($clients, $session);
        $tx = $db->getTransactionManager();
        $work = new UnitOfWork(new MapperRegistry([Document::class => $mapper], $session), $tx);
        $doc = $mapper->find(1, 7);
        self::assertSame(['title' => true], $mapper->updateFieldsAllowlist($doc));
        $rows = static fn() => $db->select('SELECT * FROM docs ORDER BY org');
        $before = $rows();
        $snapshot = $session->snapshotMap->get(Document::class, '1');
        $writes = [];
        $db->setLogger(static function ($kind, $sql, $params) use (&$writes): void {
            if ($kind === 'update') {
                $writes[] = [$sql, $params];
            }
        });

        $doc->title = 'edited';
        $tx->beginTransaction();
        $mapper->updateGraph($doc);
        self::assertSame([7, 11, 13], [$doc->org, $doc->creator, $doc->editor]);
        self::assertSame(13, $rows()[0]['updated_by']);
        self::assertSame($mapper->snapshotEntity($doc), $session->snapshotMap->get(Document::class, '1'));
        $tx->rollBack();
        self::assertSame($before, $rows());
        self::assertSame(['edited', 7, 11, 12], [$doc->title, $doc->org, $doc->creator, $doc->editor]);
        self::assertSame($snapshot, $session->snapshotMap->get(Document::class, '1'));
        self::assertSame($doc, $session->identityMap->get(Document::class, '1'));

        $session->setActor(14);
        $work->persist($doc);
        $session->setActor(15);
        $work->flush();
        self::assertSame(14, $doc->editor);
        self::assertSame(0, $work->pendingCount());
        $doc->title = 'automatic';
        $work->flush();
        $work->flush();
        $query = 'UPDATE docs SET title = :doc__title, updated_by = :actor '
            . 'WHERE id = :doc__id AND created_by = :doc__creator AND docs.org = :tenant';
        $values = ['doc__id' => 1, 'doc__creator' => 11];
        self::assertSame([
            [$query, ['doc__title' => 'edited'] + $values + ['actor' => 13, 'tenant' => 7]],
            [$query, ['doc__title' => 'edited'] + $values + ['actor' => 14, 'tenant' => 7]],
            [$query, ['doc__title' => 'automatic'] + $values + ['actor' => 15, 'tenant' => 7]],
        ], $writes);
        self::assertSame([
            ['id' => 1, 'title' => 'automatic', 'org' => 7, 'created_by' => 11, 'updated_by' => 15],
            $before[1],
        ], $rows());
        self::assertSame([7, 11, 15], [$doc->org, $doc->creator, $doc->editor]);
        self::assertSame($mapper->snapshotEntity($doc), $session->snapshotMap->get(Document::class, '1'));
        self::assertSame($doc, $session->identityMap->get(Document::class, '1'));

        // A standalone statement outside the graph binds the repository caller's explicit arguments.
        (new FullUpdatePolicyRepository($mapper))->correctCreator(1, 23, 8, 24);
        self::assertSame([
            ['id' => 1, 'title' => 'automatic', 'org' => 7, 'created_by' => 11, 'updated_by' => 15],
            ['id' => 1, 'title' => 'other', 'org' => 8, 'created_by' => 23, 'updated_by' => 24],
        ], $rows());
    }
}
