<?php
declare(strict_types=1);

namespace Test\Integration\DetachState;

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

final class Group
{
    public function __construct(public int $id, public array $members) {}
}

final class Member
{
    public int $id;
    public ?int $groupId;
    public string $name;
}

interface Repository
{
    public function find(int $id): Member;
    public function detachOne(Member $member): void;
    public function detachAll(Group $group): void;
    public function detachBatchUpdate(array $items): void;
    public function detachBatchDelete(array $items): void;
    public function dropGroup(int $id): void;
    public function save(Member $member): void;
}

/** @requires extension pdo_sqlite */
final class CodegenDetachStateTest extends TestCase
{
    private PdoClient $db;
    private MapperRegistry $registry;

    protected function setUp(): void
    {
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->db->update('CREATE TABLE teams (id INTEGER PRIMARY KEY)');
        $this->db->update('CREATE TABLE members (id INTEGER PRIMARY KEY, group_id INTEGER, name TEXT)');
        $this->db->insert('INSERT INTO teams VALUES (1), (2)');
        $this->db->insert("INSERT INTO members VALUES (1, 1, 'one'), (2, 2, 'two')");
    }

    private function mapper(string $detach = 'detachOne', bool $lookup = false): object
    {
        $name = ucfirst($detach) . ($lookup ? 'Lookup' : 'Select');
        $mode = $lookup ? ' lookup="primaryKey"' : '';
        $operation = str_starts_with($detach, 'detachBatch') ? "detachBatch=\"{$detach}\"" : "detach=\"{$detach}\"";
        $mapping = (new MappingCompiler())->compileXml(<<<XML
            <mapper namespace="Test\Integration\DetachState" classPrefix="{$name}" interface="Test\Integration\DetachState\Repository">
              <resultMap id="Member" type="Test\Integration\DetachState\Member" update="save">
                <id property="id" column="id" cast="int"/>
                <result property="groupId" column="group_id" cast="int"/>
                <result property="name" column="name"/>
              </resultMap>
              <resultMap id="Group" type="Test\Integration\DetachState\Group" delete="dropGroup">
                <id property="id" column="id"/>
                <collection property="members" resultMap="Member" columnPrefix="child_"
                            ownership="owned" deleteMode="detach" {$operation}/>
              </resultMap>
              <select id="find" resultMap="Member"{$mode}>SELECT * FROM members WHERE id = #{id}</select>
              <update id="detachOne">UPDATE members SET group_id = NULL WHERE id = #{member.id}</update>
              <update id="detachAll">UPDATE members SET group_id = NULL WHERE group_id = #{group.id}</update>
              <update id="detachBatchUpdate">
                UPDATE members SET group_id = NULL WHERE id IN
                <foreach collection="items" item="m" open="(" close=")" separator=",">#{m.id}</foreach>
              </update>
              <delete id="detachBatchDelete">
                DELETE FROM members WHERE id IN
                <foreach collection="items" item="m" open="(" close=")" separator=",">#{m.id}</foreach>
              </delete>
              <delete id="dropGroup">DELETE FROM teams WHERE id = #{id}</delete>
              <update id="save">UPDATE members SET name = #{member.name} WHERE id = #{member.id}</update>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $class = __NAMESPACE__ . '\\' . $name . 'Registry';
        $mapper = $class::create($clients, new SessionContext());
        $this->registry = new MapperRegistry([Group::class => $mapper, Member::class => $mapper], $mapper->sessionContext());
        return $this->registry->getMapper(Member::class);
    }

    public static function targets(): iterable
    {
        yield 'child ID' => ['detachOne'];
        yield 'owner predicate' => ['detachAll'];
    }

    /** @dataProvider targets */
    public function testDetachInvalidatesMembershipAndRestoresItOnRollback(string $detach): void
    {
        $mapper = $this->mapper($detach);
        $member = $mapper->find(1);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        try {
            $mapper->deleteGraph(new Group(1, $detach === 'detachOne' ? [$member] : []));
            self::assertNull($this->db->select('SELECT group_id FROM members WHERE id = 1')[0]['group_id']);
            self::assertNull($this->registry->getIdentityMap()->get(Member::class, '1'));
            self::assertNull($this->registry->getSnapshotMap()->get(Member::class, '1'));
            self::assertNull($mapper->find(1)->groupId);
        } finally {
            $tx->rollBack();
        }
        self::assertSame($member, $mapper->find(1));
        self::assertSame(1, $this->registry->getSnapshotMap()->get(Member::class, '1')['groupId']);
    }

    public static function batches(): iterable
    {
        yield 'update' => ['detachBatchUpdate', 'UPDATE members', [1, 2]];
        yield 'delete' => ['detachBatchDelete', 'DELETE FROM members', [2]];
    }

    /** @dataProvider batches */
    public function testBatchRunsBeforeTheOwnerDeleteAndOnlyEvictsWrittenKeys(string $method, string $sql, array $ids): void
    {
        $mapper = $this->mapper($method, lookup: true);
        $member = $mapper->find(1);
        $other = $mapper->find(2);
        $calls = [];
        $this->db->setLogger(static function (string $kind, string $sql, ?array $params) use (&$calls): void {
            $calls[] = [$sql, array_values($params ?? [])];
        });
        $tx = $this->db->getTransactionManager();
        $work = new UnitOfWork($this->registry, $tx);
        $tx->beginTransaction();
        try {
            $work->remove(new Group(1, [$member]));
            $work->flush();
            self::assertCount(2, $calls);
            self::assertStringStartsWith($sql, $calls[0][0]);
            self::assertStringStartsWith('DELETE FROM teams', $calls[1][0]);
            self::assertSame([[1], [1]], array_column($calls, 1));
            self::assertSame($ids, array_column($this->db->select('SELECT id FROM members ORDER BY id'), 'id'));
            self::assertSame([], $this->db->select('SELECT id FROM members WHERE group_id = 1'));
            self::assertNull($this->registry->getIdentityMap()->get(Member::class, '1'));
            self::assertNull($this->registry->getSnapshotMap()->get(Member::class, '1'));
            self::assertSame($other, $this->registry->getIdentityMap()->get(Member::class, '2'));
            self::assertSame(2, $this->registry->getSnapshotMap()->get(Member::class, '2')['groupId']);
        } finally {
            $tx->rollBack();
        }
        self::assertSame($member, $mapper->find(1));
        self::assertSame(1, $this->registry->getSnapshotMap()->get(Member::class, '1')['groupId']);
        self::assertSame([1], array_column($this->db->select('SELECT id FROM members WHERE group_id = 1'), 'id'));
    }

    public function testDetachCannotRedirectAManagedChildToAnotherRow(): void
    {
        $mapper = $this->mapper();
        $member = $mapper->find(1);
        $member->id = 2;
        try {
            $mapper->deleteGraph(new Group(1, [$member]));
            self::fail('A changed member ID cannot detach another member.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        } finally {
            self::assertSame(2, $this->db->select('SELECT group_id FROM members WHERE id = 2')[0]['group_id']);
            self::assertCount(2, $this->db->select('SELECT id FROM teams'));
        }
    }

    public function testDetachByIdPreservesUnrelatedPendingChanges(): void
    {
        $mapper = $this->mapper(lookup: true);
        $member = $mapper->find(1);
        $other = $mapper->find(2);
        $other->name = 'changed';
        $mapper->deleteGraph(new Group(1, [$member]));
        self::assertSame($other, $mapper->find(2));
        self::assertNull($mapper->find(1)->groupId);
        (new UnitOfWork($this->registry, $this->db->getTransactionManager()))->flush();
        self::assertSame('changed', $this->db->select('SELECT name FROM members WHERE id = 2')[0]['name']);
    }
}
