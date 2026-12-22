<?php
declare(strict_types=1);

namespace Test\Integration\ReadWriteScope;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use Archetype\Policy\PolicyScopeProvider;
use Archetype\Policy\SqlPolicyScope;
use PHPUnit\Framework\TestCase;
use Test\Generated\ReadWriteNames\EntryFilter;
use Test\Generated\ReadWriteNames\Page;
use Test\Generated\ReadWriteNames\ReadWriteNamesRegistry;
use Test\Generated\ReadWriteNames\ReadWriteNamesRepository;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class Entry
{
    public ?int $id = null;
    public string $label;
}

final class Folder
{
    public int $folderId;
    public array $entries;
}

interface Queries
{
    public function get(int &$__entity): Entry;
    public function listEntries(EntryFilter &$criteriaResult, Page &$paginationResult): array;
    public function visible(Page &$paginationResult, PolicyScopeProvider &$__policyScope, int &$__k): array;
    public function stream(int &$__readTx, int &$dataArg): iterable;
    public function folders(int &$index, int &$rootKey, int &$child1, int &$__newOwners): array;
    public function connect(int &$folderId, string &$label): void;
    public function disconnect(int &$folderId): void;
    public function add(Entry &$sql, string &$label): int;
    public function rename(string &$__tx, int &$result): int;
    public function cached(int &$bind): string;
    public function bulk(array &$__bulkItem, int &$__totalRowCount, int &$__finishInvalidation): int;
}

final class GeneratedReadWriteScopeTest extends TestCase
{
    private const string XML = <<<'XML'
<mapper namespace="Test\Generated\ReadWriteNames" interface="Test\Integration\ReadWriteScope\Queries">
  <resultMap id="EntryMap" type="Test\Integration\ReadWriteScope\Entry" insert="add" idStrategy="generated">
    <id property="id" column="id" cast="int"/>
    <result property="label" column="label"/>
  </resultMap>
  <resultMap id="FolderMap" type="Test\Integration\ReadWriteScope\Folder">
    <id property="folderId" column="id" cast="int"/>
    <collection property="entries" resultMap="EntryMap" columnPrefix="entry_"
                ownership="link" link="connect" unlinkByOwner="disconnect"/>
  </resultMap>
  <criteria id="EntryFilter" resultMap="EntryMap">
    <field name="id" column="id" ops="gt"/>
  </criteria>
  <pagination id="Page"/>
  <select id="get" resultMap="EntryMap" lookup="primaryKey">
    SELECT id, label FROM entries WHERE id = #{__entity}
  </select>
  <select id="listEntries" resultMap="EntryMap" criteria="EntryFilter" pagination="Page">
    SELECT id, label FROM entries ORDER BY id
  </select>
  <select id="visible" resultMap="EntryMap" pagination="Page" policyScopeParam="__policyScope">
    SELECT id, label FROM entries WHERE id > #{__k} ORDER BY id
  </select>
  <select id="stream" resultMap="EntryMap" stream="true">
    SELECT id, label FROM entries WHERE id BETWEEN #{__readTx} AND #{dataArg} ORDER BY id
  </select>
  <select id="folders" resultMap="FolderMap">
    SELECT #{index} AS id, id AS entry_id, label AS entry_label FROM entries
    WHERE id BETWEEN #{rootKey} AND #{child1} AND id != #{__newOwners} ORDER BY entry_id
  </select>
  <insert id="connect">INSERT INTO links (folder, label) VALUES (#{folderId}, #{label})</insert>
  <delete id="disconnect">DELETE FROM links WHERE folder = #{folderId}</delete>
  <insert id="add">
    INSERT INTO entries (label) VALUES (#{label})
    <selectKey keyProperty="sql.id" resultType="int">SELECT id FROM entries WHERE label = #{sql.label}</selectKey>
  </insert>
  <update id="rename">UPDATE entries SET label = #{__tx} WHERE id = #{result}</update>
  <select id="cached" resultType="string" cacheTtl="30">SELECT label FROM entries WHERE id = #{bind}</select>
  <update id="bulk" bulkParam="__bulkItem">
    UPDATE entries SET label = #{__bulkItem.label}
    WHERE id = #{__bulkItem.id} AND id BETWEEN #{__totalRowCount} AND #{__finishInvalidation}
  </update>
</mapper>
XML;

    private Queries $repo;
    private \Test\Generated\ReadWriteNames\ReadWriteNamesMapper $mapper;
    private array $calls = [];

    public static function setUpBeforeClass(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML);
        $generator = new StubGenerator();
        $generated = $generator->generate($mapping);
        $files = $generated->all();
        self::assertSame($files, $generator->generate($mapping)->all());
        GeneratedClasses::load($generated);
    }

    protected function setUp(): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE entries (id INTEGER PRIMARY KEY, label TEXT UNIQUE)');
        $db->update('CREATE TABLE links (folder INTEGER, label TEXT)');
        $db->insert("INSERT INTO entries VALUES (1, 'one'), (2, 'two'), (3, 'three')");
        $db->setLogger(function (string $kind, string $sql, ?array $params): void {
            $this->calls[] = [$sql, $params];
        });
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $this->mapper = ReadWriteNamesRegistry::create($clients, new SessionContext());
        $this->repo = new ReadWriteNamesRepository($this->mapper);
    }

    public function testSharedIdentityJoinedRowsAndCursorKeepCallerVariables(): void
    {
        $id = 2;
        $entry = $this->repo->get($id);
        self::assertSame(2, $id);
        self::assertSame($entry, $this->repo->get($id));
        self::assertCount(1, $this->calls);
        $folder = 7;
        $from = 1;
        $to = 3;
        $skip = 1;
        $folders = $this->repo->folders($folder, $from, $to, $skip);
        self::assertSame([7], array_column($folders, 'folderId'));
        self::assertSame([2, 3], array_column($folders[0]->entries, 'id'));
        self::assertSame($entry, $folders[0]->entries[0]);
        self::assertSame([7, 1, 3, 1], [$folder, $from, $to, $skip]);
        $cursor = $this->repo->stream($id, $to);
        self::assertSame([2, 3], [$id, $to]);
        self::assertSame($folders[0]->entries, iterator_to_array($cursor));
        self::assertSame([2, 3], [$id, $to]);
    }

    public function testQueryModifiersKeepTheirOriginalObjects(): void
    {
        $filter = $originalFilter = (new EntryFilter())->whereIdGt(1);
        $page = $originalPage = (new Page())->limit(1);
        self::assertSame([2], array_column($this->repo->listEntries($filter, $page), 'id'));
        self::assertSame($originalFilter, $filter);
        self::assertSame($originalPage, $page);
        $source = $originalSource = new class implements PolicyScopeProvider {
            public function providePolicyScope(): SqlPolicyScope
            {
                return new SqlPolicyScope('id > :floor', ['floor' => 2]);
            }
        };
        $lower = 0;
        self::assertSame([3], array_column($this->repo->visible($page, $source, $lower), 'id'));
        self::assertSame([$originalPage, $originalSource, 0], [$page, $source, $lower]);
    }

    public function testSelectKeyUpdatesTheEntityWithoutReplacingEitherArgument(): void
    {
        $entry = $original = new Entry();
        $label = $entry->label = 'four';
        self::assertSame(4, $this->repo->add($entry, $label));
        self::assertSame($original, $entry);
        self::assertSame(4, $entry->id);
        self::assertSame('four', $label);
    }

    public function testGraphHelperForwardsAComputedFieldToAReferenceParameter(): void
    {
        $entry = new Entry();
        $entry->label = 'four';
        $this->mapper->insertGraph($entry);
        self::assertSame(4, $entry->id);
        self::assertSame('four', $entry->label);
    }

    public function testLinkReplacementBindsOwnerAndEachChildByReference(): void
    {
        $folder = new Folder();
        $folder->folderId = 7;
        $folder->entries = [new Entry(), new Entry()];
        $folder->entries[0]->id = 1;
        $folder->entries[0]->label = 'one';
        $folder->entries[1]->id = 2;
        $folder->entries[1]->label = 'two';

        $this->mapper->updateGraph($folder);

        self::assertSame([
            ['folderId' => 7],
            ['folderId' => 7, 'label' => 'one'],
            ['folderId' => 7, 'label' => 'two'],
        ], array_column($this->calls, 1));
        self::assertSame(7, $folder->folderId);
        self::assertSame(['one', 'two'], array_column($folder->entries, 'label'));
    }

    public function testBulkFailurePreservesInputsAndInvalidatesCachedRowsInFinally(): void
    {
        $id = 1;
        self::assertSame('one', $this->repo->cached($id));
        self::assertSame('one', $this->repo->cached($id));
        self::assertSame(1, $id);
        self::assertCount(1, $this->calls);
        $items = $original = [(object)['id' => 1, 'label' => 'updated'], (object)['id' => 2, 'label' => 'three']];
        $max = 3;
        try {
            $this->repo->bulk($items, $id, $max);
            self::fail('Expected a unique constraint violation on the second row');
        } catch (\PDOException $error) {
            self::assertStringContainsString('UNIQUE', $error->getMessage());
        }
        self::assertSame([$original, 1, 3], [$items, $id, $max]);
        self::assertSame('updated', $this->repo->cached($id));
        $name = 'renamed';
        self::assertSame(1, $this->repo->rename($name, $id));
        self::assertSame(['renamed', 1], [$name, $id]);
        self::assertSame('renamed', $this->repo->cached($id));
    }
}
