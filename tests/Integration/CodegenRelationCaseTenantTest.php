<?php
declare(strict_types=1);

namespace Test\Integration\RelationCases;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\RetryPolicy;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapper\WriteGraphMapper;
use PHPUnit\Framework\TestCase;
use Test\Integration\Support\SqliteCacheFixture;
use Test\Support\GeneratedClasses;

final class Folder
{
    public int $id = 1;
    public int $tenant = 7;
    public string $title = 'old';
    public array $files = [];
    public ?Asset $featured;

    public function __construct(public iterable $assets) {}
}

class Asset
{
    public string $kind = 'asset';

    public function __construct(public int $id, public ?int $organisation = null) {}
}

final class Photo extends Asset
{
    public ?int $account = 7;
    public ?int $tenant = 7;
}

final class Clip extends Asset
{
    public ?int $company = 7;

    public function companyId(): ?int
    {
        return $this->company;
    }
}

final class Unknown extends Asset {}

interface Repository
{
    public function add(int $id, string $title, int $tenant, int $actor): void;
    public function edit(int $id, string $title, int $tenant, int $actor): void;
    public function drop(int $id, int $tenant): void;
    public function link(Folder $folder, Asset $asset, int $tenant, int $actor): void;
    public function clearLinks(Folder $folder, int $tenant): void;
    public function unlink(Folder $folder, Asset $asset, int $tenant): void;
    public function detach(Folder $folder, Asset $asset, int $tenant, int $actor): void;
    public function members(int $tenant): array;
}

interface SharedLinks extends Repository
{
    public function linkShared(Folder $folder, Asset $asset, int $actor): void;
    public function detachAll(Folder $folder, int $tenant, int $actor): void;
}

interface LazyLinks
{
    public function find(int $id, int $tenant): Folder;
    public function featured(int $folderId): Asset;
    public function link(Folder $folder, Asset $asset, int $tenant): void;
    public function clearLinks(int $id, int $tenant): void;
}

/** @group security */
final class CodegenRelationCaseTenantTest extends TestCase
{
    use SqliteCacheFixture;

    private const string XML = <<<'XML'
        <mapper namespace="Test\Integration\RelationCases" classPrefix="Folders" interface="Test\Integration\RelationCases\Repository"
                tenantColumn="org" tenantParam="tenant" auditUpdatedByColumn="author" auditActorParam="actor">
          <resultMap id="Folder" type="Test\Integration\RelationCases\Folder" insert="add" update="edit" delete="drop">
            <id property="id" column="id"/>
            <result property="title" column="title"/>
            <result property="tenant" column="org"/>
            <collection property="assets" resultMap="Asset" columnPrefix="a_" ownership="link" link="link" unlinkByOwner="clearLinks"/>
            <collection property="files" resultMap="Asset" columnPrefix="f_" ownership="owned" deleteMode="detach" detach="detach"/>
          </resultMap>
          <resultMap id="Asset" type="Test\Integration\RelationCases\Asset">
            <id property="id" column="id"/>
            <result property="kind" column="kind"/>
            <result property="organisation" column="org"/>
            <discriminator column="kind" default="base">
              <case value="photo" resultMap="Photo"/>
              <case value="clip" resultMap="Clip"/>
            </discriminator>
          </resultMap>
          <resultMap id="Photo" type="Test\Integration\RelationCases\Photo">
            <id property="id" column="id"/>
            <result property="account" column="ORG"/>
          </resultMap>
          <resultMap id="Clip" type="Test\Integration\RelationCases\Clip">
            <id property="id" column="id"/>
            <result property="company" column="org" readAccess="getter" getter="companyId"/>
          </resultMap>
          <insert id="add">INSERT INTO folders (id, title) VALUES (#{id}, #{title})</insert>
          <update id="edit">UPDATE folders SET title = #{title} WHERE id = #{id}</update>
          <delete id="drop">DELETE FROM folders WHERE id = #{id}</delete>
          <insert id="link">INSERT INTO links (folder, asset) VALUES (#{folder.id}, #{asset.id})</insert>
          <delete id="clearLinks">DELETE FROM links WHERE folder = #{folder.id}</delete>
          <delete id="unlink">DELETE FROM links WHERE folder = #{folder.id} AND asset = #{asset.id}</delete>
          <update id="detach">UPDATE files SET folder = NULL WHERE folder = #{folder.id} AND id = #{asset.id}</update>
          <select id="members" resultType="array" cacheTtl="60" cacheRegion="members">SELECT asset FROM links ORDER BY asset</select>
        </mapper>
        XML;

    private SessionContext $session;
    private array $writes = [];
    private ?\Closure $afterInsert = null;

    protected function setUp(): void
    {
        $this->setUpCache();
        $this->session = new SessionContext(tenant: 7, actor: 10);
        $this->db->update('CREATE TABLE folders (id INT, title TEXT, org INT, author INT, PRIMARY KEY (org, id))');
        $this->db->update('CREATE TABLE links (folder INT, asset INT, org INT, author INT, PRIMARY KEY (org, folder, asset))');
        $this->db->update('CREATE TABLE files (id INT, folder INT, org INT, author INT)');
        $this->db->insert('INSERT INTO files VALUES (4, 1, 7, 0), (4, 1, 8, 0)');
        $this->db->setLogger(function (string $kind, string $sql, ?array $params): void {
            if (preg_match('/^\s*(?:INSERT INTO|UPDATE|DELETE FROM) (\w+)/', $sql, $match)) {
                $this->writes[] = [$kind . ' ' . $match[1], $params, $sql];
                if ($kind === 'insert' && $match[1] === 'folders') {
                    ($this->afterInsert)?->__invoke();
                }
            }
        });
    }

    private function writer(string $xml = self::XML): WriteGraphMapper
    {
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        return ($mapping->symbols->registry)::create($this->clients, $this->session, $this->cache, $this->logger);
    }

    private function work(WriteGraphMapper $mapper): UnitOfWork
    {
        $registry = new MapperRegistry([Folder::class => $mapper], $this->session);
        return new UnitOfWork($registry, $this->db->getTransactionManager());
    }

    private function rejectTenant(callable $write): void
    {
        $events = $this->logger->summary();
        $revision = $this->cache->getQueryRevisions()->current('members');
        try {
            $write();
            self::fail('Expected a child tenant mismatch');
        } catch (\LogicException $error) {
            self::assertSame('Entity tenant does not match the session tenant.', $error->getMessage());
        }
        self::assertSame([], $this->writes);
        self::assertSame($events, $this->logger->summary());
        self::assertSame($revision, $this->cache->getQueryRevisions()->current('members'));
    }

    public function testDirectInsertChecksAllConcreteTypesBeforeWritingTheOwner(): void
    {
        $mapper = $this->writer();
        $base = new Asset(2, 7);
        $photo = new Photo(3);
        $clip = new Clip(4);
        $folder = new Folder([$base, $photo, $clip]);
        foreach ([[$base, 'organisation'], [$photo, 'account'], [$clip, 'company']] as [$asset, $path]) {
            $asset->{$path} = 8;
            $this->rejectTenant(fn() => $mapper->insertGraph($folder));
            self::assertSame([], $this->session->identityMap->getAll());
            self::assertNull($this->session->snapshotMap->get(Folder::class, '1'));
            $asset->{$path} = 7;
        }
        $photo->organisation = $clip->organisation = 8;
        $clip->company = null;
        $mapper->insertGraph($folder);
        self::assertSame(['insert folders', 'insert links', 'insert links', 'insert links'], array_column($this->writes, 0));
        self::assertSame([2, 3, 4], array_column($mapper->members(7), 'asset'));
        self::assertSame($folder, $this->session->identityMap->get(Folder::class, '1'));
        self::assertSame($mapper->snapshotEntity($folder), $this->session->snapshotMap->get(Folder::class, '1'));
    }

    public function testMatchingBaseAndCasesUseTheCapturedContext(): void
    {
        $mapper = $this->writer();
        $work = $this->work($mapper);
        $folder = new Folder([new Asset(2, 7), new Photo(3), new Clip(4)]);
        $work->add($folder);
        $this->session->setActor(42);
        $work->flush();
        self::assertSame(0, $work->pendingCount());
        self::assertCount(4, $this->writes);
        foreach ([2, 3, 4] as $index => $id) {
            [, $params, $sql] = $this->writes[$index + 1];
            self::assertSame(['folder__id' => 1, 'asset__id' => $id, 'tenant' => 7, 'actor' => 10], $params);
            self::assertSame('INSERT INTO links (folder, asset, author, org) VALUES (:folder__id, :asset__id, :actor, :tenant)', $sql);
        }
        self::assertSame([
            ['folder' => 1, 'asset' => 2, 'org' => 7, 'author' => 10],
            ['folder' => 1, 'asset' => 3, 'org' => 7, 'author' => 10],
            ['folder' => 1, 'asset' => 4, 'org' => 7, 'author' => 10],
        ], $this->db->select('SELECT * FROM links ORDER BY asset'));
    }

    public function testAChildChangedAfterPreflightIsCheckedAgainAtTheLinkCall(): void
    {
        $mapper = $this->writer();
        $clip = new Clip(4);
        $this->afterInsert = static function () use ($clip): void {
            $clip->company = 8;
        };
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        try {
            $mapper->insertGraph(new Folder([$clip]));
            self::fail('The link must recheck the current company');
        } catch (\LogicException $error) {
            self::assertStringContainsString('tenant', $error->getMessage());
            self::assertSame(['insert folders'], array_column($this->writes, 0));
        } finally {
            $tx->rollBack();
        }
        self::assertSame([], $this->db->select('SELECT * FROM folders'));
        self::assertSame([], $this->session->identityMap->getAll());
        self::assertNull($this->session->snapshotMap->get(Folder::class, '1'));
        self::assertSame(0, $this->logger->summary()['regionEvictions']);
    }

    public function testReplacementAfterRollbackChecksTheNewLastCaseBeforeUpdateOrUnlink(): void
    {
        $mapper = $this->writer();
        $work = $this->work($mapper);
        $items = new \ArrayObject([new Photo(2)]);
        $folder = new Folder($items);
        $work->add($folder);
        $work->flush();
        $snapshot = $this->session->snapshotMap->get(Folder::class, '1');
        $events = $this->logger->summary();
        $folder->title = 'new';
        $items[] = new Photo(2);
        $this->session->setActor(12);
        $work->persist($folder);
        try {
            $work->flush();
            self::fail('Expected rollback on the duplicate link');
        } catch (\PDOException $error) {
            self::assertStringContainsString('UNIQUE constraint failed: links.', $error->getMessage());
        }
        $this->session->setActor(42);
        $this->writes = [];
        $last = new Clip(4, 7);
        $last->company = 8;
        $items->exchangeArray([new Photo(3), $last]);
        $this->rejectTenant(fn() => $work->flush(FlushOptions::withoutTransaction()));
        self::assertSame(1, $work->pendingCount());
        self::assertSame($events, $this->logger->summary());
        self::assertSame($folder, $this->session->identityMap->get(Folder::class, '1'));
        self::assertSame($snapshot, $this->session->snapshotMap->get(Folder::class, '1'));
        self::assertSame([['title' => 'old']], $this->db->select('SELECT title FROM folders'));
        self::assertSame([['asset' => 2, 'author' => 10]], $this->db->select('SELECT asset, author FROM links'));

        $last->company = 7;
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $work->flush(FlushOptions::joinExisting());
        self::assertSame($events, $this->logger->summary());
        $tx->commit();
        self::assertSame($events['regionEvictions'] + 1, $this->logger->summary()['regionEvictions']);
        self::assertSame(['update folders', 'delete links', 'insert links', 'insert links'], array_column($this->writes, 0));
        self::assertSame(['folder__id' => 1, 'tenant' => 7], $this->writes[1][1]);
        self::assertSame([['title' => 'new', 'author' => 12]], $this->db->select('SELECT title, author FROM folders'));
        self::assertSame([
            ['folder' => 1, 'asset' => 3, 'org' => 7, 'author' => 12],
            ['folder' => 1, 'asset' => 4, 'org' => 7, 'author' => 12],
        ], $this->db->select('SELECT * FROM links ORDER BY asset'));
        self::assertSame($mapper->snapshotEntity($folder), $this->session->snapshotMap->get(Folder::class, '1'));
        self::assertSame(0, $work->pendingCount());
    }

    public function testAutomaticRetryRechecksTheOriginalCaseAfterRollback(): void
    {
        $work = $this->work($this->writer());
        $work->setRetryPolicy(new RetryPolicy(maxRetries: 1, sqlStates: ['23000']));
        $clip = new Clip(4);
        $folder = new Folder([new Photo(4), $clip]);
        $this->afterInsert = function () use ($folder, $clip): void {
            $this->db->getTransactionManager()->addAfterRollbackCallback(static function () use ($folder, $clip): void {
                $clip->company = 8;
                $folder->assets = [new Photo(5)];
            });
        };
        $work->add($folder);
        try {
            $work->flush();
            self::fail('The original clip changed company during rollback');
        } catch (\LogicException $error) {
            self::assertStringContainsString('tenant', $error->getMessage());
        }
        self::assertSame(1, count(array_keys(array_column($this->writes, 0), 'insert folders', true)));
        self::assertSame([], $this->db->select('SELECT * FROM links'));
        self::assertSame([], $this->session->identityMap->getAll());
        self::assertSame(1, $work->pendingCount());
        $this->session->setActor(72);
        $work->flush();
        self::assertSame([['asset' => 5, 'author' => 10]], $this->db->select('SELECT asset, author FROM links'));
    }

    public function testUnlinkAndDetachValidateOnlyTheObjectsTheyReceive(): void
    {
        $mapper = $this->writer(str_replace(
            ['classPrefix="Folders"', 'unlinkByOwner="clearLinks"'],
            ['classPrefix="Individual"', 'unlink="unlink"'],
            self::XML,
        ));
        $photo = new Photo(3);
        $file = new Clip(4);
        $folder = new Folder([new Asset(2, 7), $photo]);
        $folder->files = [$file];
        $mapper->insertGraph($folder);
        $this->writes = [];
        $photo->account = 8;
        $this->rejectTenant(fn() => $mapper->deleteGraph($folder));
        $photo->account = 7;
        $file->company = 8;
        $this->rejectTenant(fn() => $mapper->deleteGraph($folder));
        self::assertSame([2, 3], array_column($mapper->members(7), 'asset'));
        $file->company = 7;
        $mapper->deleteGraph($folder);
        self::assertSame(['delete links', 'delete links', 'update files', 'delete folders'], array_column($this->writes, 0));
        self::assertSame(['folder__id' => 1, 'asset__id' => 3, 'tenant' => 7], $this->writes[1][1]);
        self::assertSame(['folder__id' => 1, 'asset__id' => 4, 'tenant' => 7, 'actor' => 10], $this->writes[2][1]);
        self::assertSame([], $this->db->select('SELECT * FROM links'));
        self::assertSame([['folder' => null, 'author' => 10], ['folder' => 1, 'author' => 0]],
            $this->db->select('SELECT folder, author FROM files ORDER BY org'));
        self::assertNull($this->session->identityMap->get(Folder::class, '1'));
        self::assertNull($this->session->snapshotMap->get(Folder::class, '1'));
    }

    public function testOnlyTheConcreteMapHasATenantInEitherCaseOrder(): void
    {
        $xml = str_replace([
            '<result property="organisation" column="org"/>',
            '<result property="account" column="ORG"/>',
        ], '', self::XML);
        $photoCase = '<case value="photo" resultMap="Photo"/>';
        $clipCase = '<case value="clip" resultMap="Clip"/>';
        $reversed = strtr($xml, [$photoCase => $clipCase, $clipCase => $photoCase]);
        $clip = new Clip(4);
        $folder = new Folder([new Asset(2, 8), new Photo(3, 8), $clip]);
        foreach (['ClipLast' => $xml, 'ClipFirst' => $reversed] as $prefix => $variant) {
            $mapper = $this->writer(str_replace('classPrefix="Folders"', 'classPrefix="' . $prefix . '"', $variant));
            $clip->company = 8;
            $this->rejectTenant(fn() => $mapper->insertGraph($folder));
        }
        $clip->company = 7;
        $mapper->insertGraph($folder);
        self::assertSame([2, 3, 4], array_column($mapper->members(7), 'asset'));
    }

    public function testUnknownSubclassIsRejectedBeforeOwnerDml(): void
    {
        $mapper = $this->writer();
        try {
            $mapper->insertGraph(new Folder([new Photo(3), new Unknown(4)]));
            self::fail('Only declared concrete types may be linked');
        } catch (\UnexpectedValueException $error) {
            self::assertSame('Invalid child for assets', $error->getMessage());
        }
        self::assertSame([], $this->writes);
    }

    public function testBaseWriteMapDoesNotOverrideTheCaseParameterFallback(): void
    {
        $write = <<<'XML'
            <writeMap id="AssetWrite" type="Test\Integration\RelationCases\Asset">
              <field property="id" column="id"/>
              <field property="organisation" column="org"/>
            </writeMap>
            XML;
        $mapper = $this->writer(str_replace([
            'classPrefix="Folders"', 'property="organisation" column="org"', 'property="account" column="ORG"',
            '<insert id="link">', '<update id="detach">',
        ], [
            'classPrefix="Aliases"', 'property="organisation" column="base_alias"', 'property="tenant" column="case_alias"',
            $write . '<insert id="link" writeMap="AssetWrite">', '<update id="detach" writeMap="AssetWrite">',
        ], self::XML));
        $base = new Asset(2, 8);
        $photo = new Photo(3);
        $folder = new Folder([$base, $photo]);
        $this->rejectTenant(fn() => $mapper->insertGraph($folder));
        $base->organisation = 7;
        $photo->tenant = 8;
        $this->rejectTenant(fn() => $mapper->insertGraph($folder));
        $photo->tenant = 7;
        $photo->organisation = 8;
        $mapper->insertGraph($folder);
        self::assertSame([2, 3], array_column($mapper->members(7), 'asset'));
    }

    public function testUnscopedLinkAndOwnerOnlyDeletesNeedNoChildTenantPath(): void
    {
        $xml = str_replace([
            Repository::class, 'classPrefix="Folders"', 'link="link"', 'detach="detach"',
            '<result property="account" column="ORG"/>', '</mapper>',
        ], [
            SharedLinks::class, 'classPrefix="Shared"', 'link="linkShared"', 'detach="detachAll"', '',
            <<<'XML'
              <insert id="linkShared" applyTenantScope="false">
                INSERT INTO links (folder, asset) VALUES (#{folder.id}, #{asset.id})
              </insert>
              <update id="detachAll">UPDATE files SET folder = NULL WHERE folder = #{folder.id}</update>
            </mapper>
            XML,
        ], self::XML);
        $mapper = $this->writer($xml);
        $folder = new Folder([new Asset(2, 8), new Photo(3)]);
        $mapper->insertGraph($folder);
        self::assertSame(['folder__id' => 1, 'asset__id' => 2, 'actor' => 10], $this->writes[1][1]);
        $folder->assets = $folder->files = [new Unknown(4, 8)];
        $this->writes = [];
        $mapper->deleteGraph($folder);
        self::assertSame(['delete links', 'update files', 'delete folders'], array_column($this->writes, 0));
        self::assertSame(['folder__id' => 1, 'tenant' => 7, 'actor' => 10], $this->writes[1][1]);
    }

    public function testLazyAssociationIsLoadedBeforeCheckingAndReplacingItsLink(): void
    {
        $mapper = $this->writer(<<<'XML'
            <mapper namespace="Test\Integration\RelationCases" classPrefix="LazyLinks" interface="Test\Integration\RelationCases\LazyLinks"
                    tenantColumn="org" tenantParam="tenant">
              <resultMap id="Asset" type="Test\Integration\RelationCases\Asset">
                <id property="id" column="id"/>
                <result property="organisation" column="org"/>
              </resultMap>
              <resultMap id="Folder" type="Test\Integration\RelationCases\Folder">
                <id property="id" column="id"/>
                <association property="featured" select="featured" column="id" lazy="true"
                             ownership="link" link="link" unlinkByOwner="clearLinks"/>
              </resultMap>
              <select id="find" resultMap="Folder">SELECT id FROM folders WHERE id = #{id}</select>
              <select id="featured" resultMap="Asset" applyTenantScope="false">
                SELECT id, org FROM files WHERE folder = #{folderId} ORDER BY org DESC LIMIT 1
              </select>
              <delete id="clearLinks">DELETE FROM links WHERE folder = #{id}</delete>
              <insert id="link">INSERT INTO links (folder, asset) VALUES (#{folder.id}, #{asset.id})</insert>
            </mapper>
            XML);
        $this->db->insert('INSERT INTO folders (id, org) VALUES (1, 7)');
        $this->db->insert('INSERT INTO links (folder, asset, org) VALUES (1, 3, 7)');
        $this->writes = [];
        $folder = $mapper->find(1, 7);
        self::assertFalse(isset($folder->featured->id));
        $this->rejectTenant(fn() => $mapper->updateGraph($folder));
        self::assertSame(8, $folder->featured->organisation);
        self::assertSame([['asset' => 3]], $this->db->select('SELECT asset FROM links'));
        $folder->featured->organisation = 7;
        $mapper->updateGraph($folder);
        self::assertSame([['asset' => 4, 'org' => 7]], $this->db->select('SELECT asset, org FROM links'));
    }

    public function testNullTenantInACompositeIdFailsBeforeOwnerDml(): void
    {
        $xml = str_replace([
            'classPrefix="Folders"', '<result property="organisation" column="org"/>',
            '<result property="account" column="ORG"/>',
            '<result property="company" column="org" readAccess="getter" getter="companyId"/>',
        ], [
            'classPrefix="Composite"', '<id property="organisation" column="org"/>',
            '<id property="organisation" column="org"/>', '<id property="organisation" column="org"/>',
        ], self::XML);
        $mapper = $this->writer($xml);
        $photo = new Photo(3);
        $folder = new Folder([new Asset(2, 7), $photo]);
        $this->rejectTenant(fn() => $mapper->insertGraph($folder));
        $photo->organisation = 7;
        $mapper->insertGraph($folder);
        self::assertSame([2, 3], array_column($mapper->members(7), 'asset'));
    }

    public static function invalidPaths(): iterable
    {
        yield 'missing tenant on a scoped base case' => ['', 'Missing tenant path'];
        yield 'two paths for one case' => [
            '<result property="account" column="ORG"/><result property="organisation" column="org"/>',
            "Duplicate policy column 'org'",
        ];
    }

    public function testFinalCompositionRechecksCaseBindings(): void
    {
        $draft = (new MapperXmlParser())->parseDraft(self::XML);
        $compiler = new MappingCompiler();
        $compiler->validateDraft($draft);
        $draft->mapper->getResultMap('Photo')->addField(new FieldMapIr(FieldMapIr::KIND_RESULT, 'organisation', 'org'));
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("on relation 'Folder.assets' in statement 'link'");
        $compiler->compileDraft($draft);
    }

    public function testOneClassCannotChooseBetweenTwoCaseMaps(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("on relation 'Folder.assets' in statement 'link': resultMaps 'Photo' and 'Clip'");
        (new MappingCompiler())->compileXml(str_replace(Clip::class, Photo::class, self::XML));
    }

    public function testCaseWithItsOwnScopedWriteNeedsAPathEvenOnASharedBase(): void
    {
        $xml = str_replace([
            '<result property="organisation" column="org"/>', '<result property="account" column="ORG"/>',
            '<resultMap id="Photo"',
        ], ['', '', '<resultMap id="Photo" delete="drop"'], self::XML);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Missing tenant path for resultMap 'Photo' on relation 'Folder.assets' in statement 'link'");
        (new MappingCompiler())->compileXml($xml);
    }

    public function testPolymorphicDetachStillProtectsTheTenantColumn(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Cannot confirm a stable tenant column 'org' for graph 'detach'");
        (new MappingCompiler())->compileXml(str_replace('SET folder = NULL', 'SET folder = NULL, org = 7', self::XML));
    }

    /** @dataProvider invalidPaths */
    public function testAmbiguousAndMissingPathsIdentifyTheCallBeforeGeneration(string $fields, string $reason): void
    {
        $xml = str_replace('<result property="account" column="ORG"/>', $fields, self::XML);
        $compiler = new MappingCompiler();
        $draft = (new MapperXmlParser())->parseDraft($xml);
        foreach (['validateDraft', 'compileDraft'] as $method) {
            try {
                $compiler->$method($draft);
                self::fail('Invalid child policy accepted');
            } catch (MappingException $error) {
                foreach ([$reason, 'Folder.assets', 'Photo', "'link'"] as $part) {
                    self::assertStringContainsString($part, $error->description);
                }
                self::assertNotNull($error->xmlLine);
            }
        }
    }
}
