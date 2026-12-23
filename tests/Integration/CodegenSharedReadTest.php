<?php
declare(strict_types=1);

namespace Test\Integration\SharedRead;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;
use Test\Support\SqliteAccess;

class Member
{
    public int $id;

    public function number(): int
    {
        return $this->id;
    }
}

final class Arm
{
    public int $id;
    public Member $member;
}

final class LinkedMember extends Member
{
    public Group $group;
}

final class Group
{
    public int $id;
    public \ArrayObject $members;
}

interface GroupQueries
{
    public function group(int $id): Group;
    public function members(int $groupId): array;
}

final class Tag
{
    public int $id;
    public int $ownerId;
    public Pair $owner;
}

final class Pair
{
    public int $id;
    public Arm $left;
    public Arm $right;
    public Member $later;
    public array $tags;
}

interface Queries
{
    public function pairs(): array;
    public function member(int $id): Member;
    public function tags(array $owners): array;
}

interface JoinedPairs
{
    public function pairs(): array;
}

final class CodegenSharedReadTest extends TestCase
{
    public function testSharedOwnedMapsKeepBothJoinPathsAndTheirColumnChecks(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Generated\JoinedPairs" interface="Test\Integration\SharedRead\JoinedPairs">
              <resultMap id="Pair" type="Test\Integration\SharedRead\Pair">
                <id property="id" column="id"/>
                <association property="left" resultMap="Arm" columnPrefix="l_" ownership="owned"/>
                <association property="right" resultMap="Arm" columnPrefix="r_" ownership="owned"/>
              </resultMap>
              <resultMap id="Arm" type="Test\Integration\SharedRead\Arm">
                <id property="id" column="id"/>
                <association property="member" resultMap="Member" columnPrefix="m_" ownership="owned"/>
              </resultMap>
              <resultMap id="Member" type="Test\Integration\SharedRead\Member">
                <id property="id" column="id"/>
              </resultMap>
              <select id="pairs" resultMap="Pair">
                SELECT 1 AS id, 10 AS l_id, 11 AS l_m_id, 20 AS r_id, 21 AS r_m_id
                UNION ALL SELECT 2, 30, 21, 40, 31 ORDER BY id
              </select>
            </mapper>
            XML;
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $mapping = $compiler->compileXml($xml);
        $paths = $mapping->select('pairs')->relations->joined;
        self::assertSame(['l_', 'l_m_', 'r_', 'r_m_'], array_column($paths, 'prefix'));
        $draft = (new MapperXmlParser())->parseDraft($xml);
        $compiler->validateDraft($draft);
        $generated = $generator->generate($compiler->compileDraft($draft));
        self::assertSame($generator->generate($mapping)->all(), $generated->all());
        GeneratedClasses::load($generated);
        $db = new PdoClient(new SqliteAccess([]));
        $calls = 0;
        $db->setLogger(static function () use (&$calls): void {
            ++$calls;
        });
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mapper = $mapping->symbols->registry::create($clients, new SessionContext());
        [$first, $second] = $mapper->pairs();
        self::assertSame(1, $calls);
        self::assertSame([10, 20, 30, 40], [$first->left->id, $first->right->id, $second->left->id, $second->right->id]);
        self::assertSame([11, 21, 31], [$first->left->member->id, $first->right->member->id, $second->right->member->id]);
        self::assertSame($first->right->member, $second->left->member);

        $duplicate = '<association property="later" resultMap="Member" columnPrefix="r_m_"/>';
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(
            "Column collision for 'r_m_id' between 'Pair -> later(Member)' and 'Pair -> right(Arm) -> member(Member)'"
        );
        $compiler->compileXml(str_replace('<association property="right"', $duplicate . '<association property="right"', $xml));
    }

    public function testLazyCollectionEndsTraversalBeforeADiscriminatorReturnsToTheSameOwner(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Generated\Group" interface="Test\Integration\SharedRead\GroupQueries">
              <resultMap id="Group" type="Test\Integration\SharedRead\Group">
                <id property="id" column="id"/>
                <collection property="members" column="id" select="members" lazy="true" collectionClass="ArrayObject"/>
              </resultMap>
              <resultMap id="Member" type="Test\Integration\SharedRead\Member">
                <id property="id" column="id"/>
                <discriminator column="id"><case value="7" resultMap="Linked"/></discriminator>
              </resultMap>
              <resultMap id="Linked" type="Test\Integration\SharedRead\LinkedMember">
                <id property="id" column="id"/>
                <association property="group" column="group_id" select="group"/>
              </resultMap>
              <select id="group" resultMap="Group">SELECT #{id} AS id</select>
              <select id="members" resultMap="Member">SELECT 7 AS id, #{groupId} AS group_id</select>
            </mapper>
            XML;
        $compiler = new MappingCompiler();
        $mapping = $compiler->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $calls = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $params) use (&$calls): void {
            $calls[] = $params;
            if (count($calls) > 3) {
                throw new \LogicException('The same lazy read was repeated');
            }
        });
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mapper = $mapping->symbols->registry::create($clients, new SessionContext());
        $group = $mapper->group(1);
        $members = $group->members;
        self::assertSame([['id' => 1]], $calls);
        self::assertSame($group, $members[0]->group);
        self::assertCount(1, $members);
        self::assertSame([['id' => 1], ['groupId' => 1], ['id' => 1]], $calls);

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Group.members [select members] -> Member case Linked.group [select group] -> Group');
        $compiler->compileXml(str_replace(' lazy="true"', '', $xml));
    }

    public function testSharedSelectAcrossPathsAndLazyBoundaryOnColdAndWarmReads(): void
    {
        $mapping = (new MappingCompiler())->compileFile(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-shared-read.xml'));
        $generated = (new StubGenerator())->generate($mapping);
        $code = $generated->all()[str_replace('\\', '/', $mapping->symbols->mapper) . '.php'];
        self::assertStringNotContainsString('__depth', $code);
        GeneratedClasses::load($generated);
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE pairs (id INTEGER PRIMARY KEY)');
        $db->insert('INSERT INTO pairs VALUES (1),(2),(3)');
        $db->update('CREATE TABLE tags (owner_id INTEGER, tag_id INTEGER)');
        $db->insert('INSERT INTO tags VALUES (3,30),(3,31),(1,10)');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $calls = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $params) use (&$calls): void {
            $calls[] = array_values($params ?? []);
        });
        foreach ([[[], [7], [7], [3, 2], [1]], [[], [7], [7]]] as $expected) {
            $calls = [];
            $mapper = $mapping->symbols->registry::create($clients, new SessionContext(), $cache);
            $pairs = $mapper->pairs();
            self::assertSame($expected, $calls);
            self::assertSame([3, 2, 1], array_column($pairs, 'id'));
            self::assertSame([[31, 30], [], [10]], array_map(fn(Pair $p) => array_column($p->tags, 'id'), $pairs));
            foreach ($pairs as $pair) {
                self::assertNotSame($pair->left, $pair->right);
                self::assertSame($pairs[0]->left->member, $pair->left->member);
                self::assertSame($pair->left->member, $pair->right->member);
                foreach ($pair->tags as $tag) {
                    self::assertSame($pair, $tag->owner);
                }
            }
            self::assertSame(8, $pairs[0]->later->number());
            self::assertSame(8, $pairs[0]->later->number());
            self::assertSame([...$expected, [8]], $calls);
        }
    }
}
