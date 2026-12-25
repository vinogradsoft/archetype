<?php
declare(strict_types=1);

namespace Test\Integration\OwnedBatch;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Planning\PropertyReadKind;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\E2E\UserProjects\Project;
use Archetype\E2E\UserProjects\User;
use Archetype\Mapper\ContextualWriteGraphMapper;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;
use Test\Support\SqliteAccess;

final class Team
{
    /** @param list<Member> $members */
    public function __construct(public int $id, public array $members) {}
}

final class TeamWithGetters
{
    public int $id = 10;
    public array $members = [];

    public function getMembers(): \Generator
    {
        yield from $this->members;
    }

    public function getList(): array
    {
        return $this->members;
    }
}

final class Member
{
    public int $id;
    public int $teamId;
    public string $name;
}

interface Repository
{
    public function find(int $id): Member;
    public function addTeam(int $id): void;
    public function addMembers(array $items): void;
    public function renameMembers(array $items): void;
    public function saveMember(Member $member, array $fields): void;
}

/** @requires extension pdo_sqlite */
final class CodegenOwnedBatchStateTest extends TestCase
{
    private const string XML = <<<'XML'
        <mapper namespace="Test\Integration\OwnedBatch" classPrefix="Teams" interface="Test\Integration\OwnedBatch\Repository">
          <resultMap id="Member" type="Test\Integration\OwnedBatch\Member" update="saveMember">
            <id property="id" column="id" cast="int"/>
            <result property="teamId" column="team_id" cast="int"/>
            <result property="name" column="name"/>
          </resultMap>
          <resultMap id="Team" type="Test\Integration\OwnedBatch\Team" insert="addTeam">
            <id property="id" column="id" cast="int"/>
            <collection property="members" resultMap="Member" columnPrefix="member_" ownership="owned"
                        batchChunk="2" insertBatch="addMembers" updateBatch="renameMembers"/>
          </resultMap>
          <select id="find" resultMap="Member">SELECT id, team_id, name FROM members WHERE id = #{id}</select>
          <insert id="addTeam">INSERT INTO teams VALUES (#{id})</insert>
          <insert id="addMembers">
            INSERT INTO members (id, team_id, name) VALUES
            <foreach collection="items" item="m" separator=",">(#{m.id}, #{m.teamId}, #{m.name})</foreach>
          </insert>
          <update id="renameMembers">
            UPDATE members
            <set>
              name = CASE id
              <foreach collection="items" item="m" separator=" ">WHEN #{m.id} THEN #{m.name}</foreach>
              END
            </set>
            WHERE id IN <foreach collection="items" item="m" open="(" close=")" separator=",">#{m.id}</foreach>
          </update>
          <update id="saveMember">
            UPDATE members
            <set>
              <if test="fields.name">name = #{member.name},</if>
              <if test="fields.teamId">team_id = #{member.teamId},</if>
            </set>
            WHERE id = #{member.id}
          </update>
        </mapper>
        XML;

    private PdoClient $db;
    private TeamsMapper $mapper;
    private MapperRegistry $registry;

    protected function setUp(): void
    {
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->db->update('CREATE TABLE teams (id INTEGER PRIMARY KEY)');
        $this->db->update('CREATE TABLE members (id INTEGER PRIMARY KEY, team_id INTEGER, name TEXT)');
        $this->db->insert("INSERT INTO members VALUES (1, 10, 'first'), (2, 10, 'second')");
        $this->mapper = $this->generate(self::XML);
    }

    private function generate(string $xml): object
    {
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $class = __NAMESPACE__ . '\\' . $mapping->mapper->getClassPrefix() . 'Registry';
        $mapper = $class::create($clients, new SessionContext());
        $this->registry = new MapperRegistry([Team::class => $mapper, Member::class => $mapper], $mapper->sessionContext());
        return $this->registry->getMapper(Member::class);
    }

    public function testWritingACollectionOnlyRequiresThePlannedReadOfItsOwner(): void
    {
        $xml = str_replace('insert="addTeam"', 'insert="addTeam" assign="setter"', self::XML);
        $compiler = new MappingCompiler();
        $mapping = $compiler->compileXml($xml);
        $team = $mapping->objects->results['Team'];
        self::assertNotInstanceOf(ContextualWriteGraphMapper::class, $this->mapper);
        self::assertSame(['members'], array_keys(array_diff_key($team->paths, $team->properties)));
        self::assertSame(PropertyReadKind::Property, $team->paths['members']->kind);
        self::assertSame(PropertyReadKind::Reflection, $team->paths['members']->access(typeKnown: false));

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Team::getMembers()');
        $compiler->compileXml(str_replace(
            ['insert="addTeam"', '<id property="id"'],
            ['insert="addTeam" readAccess="getter"', '<id readAccess="reflection" property="id"'],
            $xml,
        ));
    }

    public function testReplayDependsOnTheSelectedReaderOfAnUnscopedCollection(): void
    {
        $xml = str_replace(
            ['\Team" insert="addTeam"', '<id property="id"'],
            ['\TeamWithGetters" insert="addTeam" readAccess="getter"', '<id readAccess="reflection" property="id"'],
            self::XML,
        );
        $compiler = new MappingCompiler();
        self::assertTrue($compiler->compileXml($xml)->writes->graph->contextual);
        $array = str_replace('property="members"', 'property="list"', $xml);
        self::assertFalse($compiler->compileXml($array)->writes->graph->contextual);
    }

    private function member(int $id): Member
    {
        $member = new Member();
        $member->id = $id;
        $member->teamId = 10;
        $member->name = 'member-' . $id;
        return $member;
    }

    public function testInsertRegistersEachChildAcrossChunksAndRollbackRestoresBothMaps(): void
    {
        $members = [$this->member(3), $this->member(4), $this->member(5)];
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        try {
            $this->mapper->insertGraph(new Team(10, $members));
            foreach ($members as $member) {
                $key = (string)$member->id;
                self::assertSame($member, $this->registry->getIdentityMap()->get(Member::class, $key));
                self::assertSame($this->mapper->snapshotEntity($member), $this->registry->getSnapshotMap()->get(Member::class, $key));
                self::assertSame($member, $this->mapper->find($member->id));
            }
        } finally {
            $tx->rollBack();
        }
        foreach ($members as $member) {
            self::assertNull($this->registry->getIdentityMap()->get(Member::class, (string)$member->id));
            self::assertNull($this->registry->getSnapshotMap()->get(Member::class, (string)$member->id));
        }
        self::assertSame([], $this->db->select('SELECT id FROM members WHERE id > 2'));
    }

    public function testBatchUpdateEvictsStaleManagedCopyAndRestoresItOnRollback(): void
    {
        $original = $this->mapper->find(1);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        try {
            $this->mapper->updateGraph(new Team(10, [$this->member(1)]));
            self::assertSame('member-1', $this->db->select('SELECT name FROM members WHERE id = 1')[0]['name']);
            self::assertSame('member-1', $this->mapper->find(1)->name);
        } finally {
            $tx->rollBack();
        }
        self::assertSame($original, $this->mapper->find(1));
        self::assertSame('first', $this->registry->getSnapshotMap()->get(Member::class, '1')['name']);
    }

    public function testFailedFinalChunkRollsBackTheWholeCascadeAndCanBeRetriedOnce(): void
    {
        $this->db->insert("INSERT INTO members VALUES (3, 10, 'third')");
        $this->db->update("CREATE TRIGGER block_last BEFORE UPDATE ON members WHEN NEW.id = 3
            BEGIN SELECT RAISE(ABORT, 'blocked last chunk'); END");
        $members = [$this->mapper->find(1), $this->mapper->find(2), $this->mapper->find(3)];
        foreach ($members as $member) {
            $member->name = 'new-' . $member->id;
        }
        $work = new UnitOfWork($this->registry, $this->db->getTransactionManager());
        $work->persist(new Team(10, $members));
        $calls = [];
        $this->db->setLogger(static function (string $kind, string $sql, ?array $params) use (&$calls): void {
            if (str_starts_with($sql, 'UPDATE')) {
                $calls[] = [$sql, array_values($params ?? [])];
            }
        });
        try {
            $work->flush();
            self::fail('The last chunk should fail.');
        } catch (\Throwable $error) {
            self::assertStringContainsString('blocked last chunk', $error->getMessage());
        }
        $original = ['first', 'second', 'third'];
        self::assertSame($original, array_column($this->db->select('SELECT name FROM members ORDER BY id'), 'name'));
        foreach ($members as $index => $member) {
            $id = (string)$member->id;
            self::assertSame($member, $this->registry->getIdentityMap()->get(Member::class, $id));
            self::assertSame(['teamId' => 10, 'name' => $original[$index]], $this->registry->getSnapshotMap()->get(Member::class, $id));
        }
        self::assertSame([[1, 'new-1', 2, 'new-2', 1, 2], [3, 'new-3', 3]], array_column($calls, 1));
        $failed = $calls;
        $calls = [];
        $this->db->update('DROP TRIGGER block_last');
        $work->flush();
        self::assertSame($failed, $calls);
        foreach ($members as $member) {
            $id = (string)$member->id;
            self::assertSame($member, $this->registry->getIdentityMap()->get(Member::class, $id));
            self::assertSame($this->mapper->snapshotEntity($member), $this->registry->getSnapshotMap()->get(Member::class, $id));
        }
        self::assertSame(['new-1', 'new-2', 'new-3'], array_column($this->db->select('SELECT name FROM members ORDER BY id'), 'name'));
        $work->flush();
        self::assertSame($failed, $calls);
    }

    public function testBatchUpdateAdvancesOnlyColumnsActuallyWritten(): void
    {
        $member = $this->mapper->find(1);
        $member->name = 'renamed';
        $member->teamId = 11;
        $this->mapper->updateGraph(new Team(10, [$member]));
        self::assertSame(['teamId' => 10, 'name' => 'renamed'], $this->registry->getSnapshotMap()->get(Member::class, '1'));
        self::assertSame(10, $this->db->select('SELECT team_id FROM members WHERE id = 1')[0]['team_id']);
        (new UnitOfWork($this->registry, $this->db->getTransactionManager()))->flush();
        self::assertSame(11, $this->db->select('SELECT team_id FROM members WHERE id = 1')[0]['team_id']);
    }

    public function testBatchUpdateRejectsChangedManagedKeyBeforeFirstRowIsWritten(): void
    {
        $member = $this->mapper->find(1);
        $member->id = 2;
        try {
            $this->mapper->updateGraph(new Team(10, [$member]));
            self::fail('A managed child cannot overwrite a different member.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        } finally {
            self::assertSame('second', $this->db->select('SELECT name FROM members WHERE id = 2')[0]['name']);
        }
    }

    public function testRelationOnlyUpdateCannotTurnAMaskIntoAFullCascade(): void
    {
        $team = new Team(10, [$this->member(1)]);
        try {
            $this->mapper->updateGraph($team, ['name' => true]);
            self::fail('No field update is declared on Team.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Partial update requires', $error->getMessage());
        } finally {
            self::assertSame('first', $this->db->select('SELECT name FROM members WHERE id = 1')[0]['name']);
        }
    }

    public function testTwoAssignmentsUseTheirMappedNamesAndKeepTheManagedInstance(): void
    {
        $mapper = $this->generate(str_replace(
            ['classPrefix="Teams"', 'name = CASE id'],
            ['classPrefix="Both"', 'team_id = CASE id
               <foreach collection="items" item="row" separator=" ">WHEN #{row.id} THEN #{row.teamId}</foreach>
               END, name = CASE id'],
            self::XML
        ));
        $first = $mapper->find(1);
        $second = $mapper->find(2);
        $first->teamId = 11;
        $first->name = 'changed';
        $second->teamId = 12;
        $mapper->updateGraph(new Team(10, [$first, $second]));
        foreach ([$first, $second] as $member) {
            self::assertSame($member, $this->registry->getIdentityMap()->get(Member::class, (string)$member->id));
            self::assertSame($mapper->snapshotEntity($member), $this->registry->getSnapshotMap()->get(Member::class, (string)$member->id));
        }
        self::assertSame([11, 12], array_column($this->db->select('SELECT team_id FROM members ORDER BY id'), 'team_id'));
    }

    private function computedMapper(): object
    {
        return $this->generate(str_replace(
            ['classPrefix="Teams"', 'THEN #{m.name}'],
            ['classPrefix="Computed"', 'THEN UPPER(#{m.name})'],
            self::XML
        ));
    }

    public function testComputedAssignmentCannotBeOverwrittenByAnEvictedAutoUpdate(): void
    {
        $mapper = $this->computedMapper();
        $member = $mapper->find(1);
        $member->name = 'mixed Case';
        $work = new UnitOfWork($this->registry, $this->db->getTransactionManager());
        $work->persist(new Team(10, [$member]));
        try {
            $work->flush();
            self::fail('An automatic write with an unknown baseline would overwrite the computed value.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('evicted', $error->getMessage());
        }
        self::assertSame('first', $this->db->select('SELECT name FROM members WHERE id = 1')[0]['name']);
        self::assertSame($member, $this->registry->getIdentityMap()->get(Member::class, '1'));
    }

    public function testComputedBatchAssignmentEvictsOnlyAffectedEntities(): void
    {
        $mapper = $this->computedMapper();
        $first = $mapper->find(1);
        $second = $mapper->find(2);
        $first->name = 'mixed Case';
        $mapper->updateGraph(new Team(10, [$first]));
        self::assertNull($this->registry->getIdentityMap()->get(Member::class, '1'));
        self::assertNull($this->registry->getSnapshotMap()->get(Member::class, '1'));
        self::assertSame('MIXED CASE', $mapper->find(1)->name);
        self::assertSame($second, $mapper->find(2));
    }

    public function testBatchSnapshotUsesBoundValuesEvenIfALoggerEditsTheObject(): void
    {
        $first = $this->mapper->find(1);
        $first->name = 'stored';
        $this->db->setLogger(function () use ($first): void {
            $this->db->setLogger(null);
            $first->name = 'pending';
        });
        $this->mapper->updateGraph(new Team(10, [$first]));
        self::assertSame('stored', $this->registry->getSnapshotMap()->get(Member::class, '1')['name']);
        self::assertSame('stored', $this->db->select('SELECT name FROM members WHERE id = 1')[0]['name']);
        (new UnitOfWork($this->registry, $this->db->getTransactionManager()))->flush();
        self::assertSame('pending', $this->db->select('SELECT name FROM members WHERE id = 1')[0]['name']);
    }

    public function testAChunkWithoutAllChildIdentifiersIsRejectedBeforeItsStatement(): void
    {
        $member = $this->member(2);
        unset($member->id);
        $calls = [];
        $this->db->setLogger(static function (string $kind) use (&$calls): void {
            $calls[] = $kind;
        });
        try {
            $this->mapper->updateGraph(new Team(10, [$this->member(1), $member]));
            self::fail('Missing child key');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Missing child identifier for renameMembers', $error->getMessage());
        }
        self::assertSame([], $calls);
        self::assertSame([], $this->registry->getIdentityMap()->getAll());
        self::assertNull($this->registry->getSnapshotMap()->get(Member::class, '1'));
    }

    public function testConflictingIdsCannotWriteOneValueAndRememberAnother(): void
    {
        $other = $this->member(1);
        $other->name = 'conflicting';
        try {
            $this->mapper->updateGraph(new Team(10, [$this->member(1), $other]));
            self::fail('Two CASE branches refer to the same ID.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Duplicate child identifier', $error->getMessage());
        }
        self::assertSame('first', $this->db->select('SELECT name FROM members WHERE id = 1')[0]['name']);
    }

    public function testGeneratedIdsCannotBeDistributedByASingleInsertBatch(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('insertBatch');
        (new MappingCompiler())->validateXml(str_replace(
            'update="saveMember"', 'idStrategy="generated" update="saveMember"', self::XML
        ));
    }

    private function trackRenames(): void
    {
        $this->db->update('CREATE TABLE renames (member_id INTEGER)');
        $this->db->update('CREATE TRIGGER track_rename AFTER UPDATE OF name ON members
            BEGIN INSERT INTO renames VALUES (NEW.id); END');
    }

    public static function detectedChanges(): iterable
    {
        yield 'name saved by batch' => [false, false];
        yield 'pending team change also needs an update' => [true, false];
        yield 'name saved by batch with swapped guards' => [false, true];
        yield 'remaining team change uses the name guard' => [true, true];
    }

    /** @dataProvider detectedChanges */
    public function testFlushDoesNotWriteTheSameColumnAgainAfterACascade(bool $move, bool $swapped): void
    {
        $this->trackRenames();
        $mapper = $swapped ? $this->generate(strtr(self::XML, [
            'classPrefix="Teams"' => 'classPrefix="SwappedTeams"',
            'fields.teamId' => 'fields.name', 'fields.name' => 'fields.teamId',
        ])) : $this->mapper;
        $member = $mapper->find(1);
        $member->name = 'renamed';
        if ($move) {
            $member->teamId = 11;
        }
        $work = new UnitOfWork($this->registry, $this->db->getTransactionManager());
        $work->persist(new Team(10, [$member]));
        $work->flush();
        self::assertSame([1], array_column($this->db->select('SELECT member_id FROM renames'), 'member_id'));
        self::assertSame(
            [['name' => 'renamed', 'team_id' => $move ? 11 : 10]],
            $this->db->select('SELECT name, team_id FROM members WHERE id = 1')
        );
        $work->flush();
        self::assertSame([1], array_column($this->db->select('SELECT member_id FROM renames'), 'member_id'));
    }

    public function testExplicitChildRequestIsNotRemovedFromTheQueue(): void
    {
        $this->trackRenames();
        $member = $this->mapper->find(1);
        $member->name = 'renamed';
        $work = new UnitOfWork($this->registry, $this->db->getTransactionManager());
        $work->persist(new Team(10, [$member]));
        $work->markDirty($member, ['name']);
        $work->flush();
        self::assertSame([1, 1], array_column($this->db->select('SELECT member_id FROM renames'), 'member_id'));
    }

    public function testRetryAfterAPartialCascadeRestoresTheOriginalChangeSet(): void
    {
        $this->db->update("CREATE TRIGGER fail_team BEFORE UPDATE OF team_id ON members
            BEGIN SELECT RAISE(ABORT, 'blocked team change'); END");
        $member = $this->mapper->find(1);
        $member->name = 'renamed';
        $member->teamId = 11;
        $work = new UnitOfWork($this->registry, $this->db->getTransactionManager());
        $work->persist(new Team(10, [$member]));
        try {
            $work->flush();
            self::fail('Expected the second operation to fail.');
        } catch (\Throwable $error) {
            self::assertStringContainsString('blocked team change', $error->getMessage());
        }
        self::assertSame('first', $this->registry->getSnapshotMap()->get(Member::class, '1')['name']);
        self::assertSame('first', $this->db->select('SELECT name FROM members WHERE id = 1')[0]['name']);
        $this->db->update('DROP TRIGGER fail_team');
        $work->flush();
        self::assertSame([['name' => 'renamed', 'team_id' => 11]], $this->db->select('SELECT name, team_id FROM members WHERE id = 1'));
    }

    public function testAReadOrManualSnapshotIsNotEvidenceOfAGraphWrite(): void
    {
        $first = $this->mapper->find(1);
        $second = $this->mapper->find(2);
        $first->name = 'first update';
        $second->name = 'second update';
        $work = new UnitOfWork($this->registry, $this->db->getTransactionManager());
        $work->persist(new Team(10, [$first]));
        $this->db->setLogger(function () use ($work, $second): void {
            $this->db->setLogger(null);
            $work->snapshot($second);
        });
        $work->flush();
        self::assertSame('second update', $this->db->select('SELECT name FROM members WHERE id = 2')[0]['name']);
    }

    public function testObserverEditsAfterTheCascadeStillWaitForTheNextFlush(): void
    {
        $member = $this->mapper->find(1);
        $member->name = 'bound';
        $work = new UnitOfWork($this->registry, $this->db->getTransactionManager());
        $work->persist(new Team(10, [$member]));
        $this->db->setLogger(function () use ($member): void {
            $this->db->setLogger(null);
            $member->name = 'next';
        });
        $work->flush();
        self::assertSame('bound', $this->db->select('SELECT name FROM members WHERE id = 1')[0]['name']);
        $work->flush();
        self::assertSame('next', $this->db->select('SELECT name FROM members WHERE id = 1')[0]['name']);
    }

    public function testRollingBackASecondWriteRestoresTheFirstFieldMask(): void
    {
        $this->trackRenames();
        $first = $this->mapper->find(1);
        $second = $this->mapper->find(2);
        $second->name = 'next';
        $second->teamId = 11;
        $tx = $this->db->getTransactionManager();
        $work = new UnitOfWork($this->registry, $tx);
        $work->persist(new Team(10, [$first]));
        $this->db->setLogger(function () use ($tx, $second): void {
            $this->db->setLogger(null);
            $this->mapper->updateGraph($second, ['name' => true]);
            $tx->beginTransaction();
            try {
                $this->mapper->updateGraph($second, ['teamId' => true]);
            } finally {
                $tx->rollBack();
            }
        });
        $work->flush();
        self::assertSame([['name' => 'next', 'team_id' => 11]], $this->db->select('SELECT name, team_id FROM members WHERE id = 2'));
        self::assertSame([1, 2], array_column($this->db->select('SELECT member_id FROM renames ORDER BY member_id'), 'member_id'));
    }

    public static function identityOrder(): iterable
    {
        yield 'control - owner first' => [false];
        yield 'same graph - child attached first' => [true];
    }

    /** @dataProvider identityOrder */
    public function testOwnedUpdateCanUseTheOwnerRegardlessOfIdentityOrder(bool $childFirst): void
    {
        $this->db->update('CREATE TABLE archetype_e2e_users (id INTEGER PRIMARY KEY, email TEXT)');
        $this->db->update('CREATE TABLE archetype_e2e_projects (id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT)');
        $this->db->insert("INSERT INTO archetype_e2e_users VALUES (10,'old@example.com')");
        $this->db->insert("INSERT INTO archetype_e2e_projects VALUES (100,10,'alpha')");
        $registry = GeneratedClasses::loadXml(ProjectRoot::path('tests/fixtures/xml/e2e/e2e-user-projects.xml'));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $context = new SessionContext();
        $mapper = $registry::create($clients, $context);
        $maps = new MapperRegistry([User::class => $mapper, Project::class => $mapper], $context);
        $work = new UnitOfWork($maps, $this->db->getTransactionManager());
        if ($childFirst) {
            $project = new Project();
            $project->id = 100;
            $project->userId = 10;
            $project->name = 'alpha';
            $work->attach($project);
        }
        $user = $mapper->getUser(10);
        if ($childFirst) {
            self::assertSame($project, $user->projects[0]);
        }
        $user->email = 'new@example.com';
        $user->projects[0]->name = 'beta';
        $updates = [];
        $this->db->setLogger(static function (string $kind, string $sql) use (&$updates): void {
            if ($kind === 'update') {
                $updates[] = $sql;
            }
        });
        $work->flush();
        $work->flush();
        self::assertSame('beta', $this->db->select('SELECT name FROM archetype_e2e_projects WHERE id=100')[0]['name']);
        self::assertSame('new@example.com', $this->db->select('SELECT email FROM archetype_e2e_users WHERE id=10')[0]['email']);
        self::assertCount(2, $updates);
        self::assertStringContainsString('archetype_e2e_users', $updates[0]);
        self::assertStringContainsString('archetype_e2e_projects', $updates[1]);
    }

    public function testBatchOnlyChildDoesNotNeedAnIndividualUpdateAfterItsParentWroteIt(): void
    {
        $mapper = $this->generate(str_replace(
            ['classPrefix="Teams"', ' update="saveMember"'],
            ['classPrefix="NoSelf"', ''],
            self::XML
        ));
        $member = $mapper->find(1);
        $member->name = 'renamed';
        $work = new UnitOfWork($this->registry, $this->db->getTransactionManager());
        $work->persist(new Team(10, [$member]));
        $work->flush();
        self::assertSame('renamed', $this->db->select('SELECT name FROM members WHERE id = 1')[0]['name']);
    }

    public function testGraphBatchKeepsUnrelatedPrimaryKeyLookupsManaged(): void
    {
        $mapper = $this->generate(str_replace(
            ['classPrefix="Teams"', 'id="find"'],
            ['classPrefix="Lookup"', 'id="find" lookup="primaryKey"'],
            self::XML
        ));
        $second = $mapper->find(2);
        $second->name = 'pending';
        $mapper->updateGraph(new Team(10, [$this->member(1)]));
        self::assertSame($second, $mapper->find(2));
        self::assertSame('member-1', $mapper->find(1)->name);
        (new UnitOfWork($this->registry, $this->db->getTransactionManager()))->flush();
        self::assertSame('pending', $this->db->select('SELECT name FROM members WHERE id = 2')[0]['name']);
    }
}
