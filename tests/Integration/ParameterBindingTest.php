<?php
declare(strict_types=1);

namespace Test\Integration\BlogParams;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Output\GenerationPublisher;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Diagnostics\StatementExplanation;
use Archetype\Mapper\SessionContext;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;
use PHPUnit\Framework\TestCase;
use Test\Support\SqliteAccess;

final class User
{
    public array $posts = [];

    public function __construct(public int $id) {}
}

final class GetterUser
{
    public function __construct(public int $id) {}

    public function getId(): int
    {
        return $this->id + 1;
    }
}

final class UserWithOverload
{
    public function __construct(public int $id) {}

    public function getId(int $other): int
    {
        return $other;
    }
}

final class Post
{
    public int $id;
    public int $userId;
}

interface CreateQueries
{
    public function add(User $user, User $source): int;
}

interface BlogQueries
{
    /** @return list<Post> */
    public function getPostsByUser(User $user): array;
    public function byGetter(GetterUser $user): array;
    public function byOverload(UserWithOverload $user): array;
    public function byNullable(?User $user): array;
    public function byId(User $user, int $id): array;
    public function byPair(User $user, User $other): array;
}

class Account
{
    public function __construct(private int $id) {}
}

final class ChildAccount extends Account {}

final class HookedAccount
{
    public int $id {
        get => 8;
    }
}

interface AccountContract {}

interface ContractQueries
{
    public function read(AccountContract $user): array;
}

final class ComputedAccount implements AccountContract
{
    public static int $calls = 0;

    public function getId(int $default = 7): int
    {
        ++self::$calls;
        return $default;
    }

    public function number(): int
    {
        return 19;
    }

    public static function getStaticId(): int
    {
        return 31;
    }
}

final class MagicMethods
{
    public int $id = 9;

    public function __call(string $name, array $arguments): int
    {
        return match ($name) {
            'customerNumber' => 47,
            'getId' => 25,
            default => throw new \BadMethodCallException($name),
        };
    }
}

interface MappedQueries
{
    public function typed(ComputedAccount $user): array;
    public function dynamic(object $user): array;
}

interface MagicQueries
{
    public function read(MagicMethods $user): array;
}

final class MagicAccount
{
    public function __get(string $name): int
    {
        return $name === 'id' ? 14 : 0;
    }
}

#[Mapper(namespace: 'Test\Generated\BlogParams')]
interface AttributeQueries
{
    #[Select(sql: 'SELECT #{id} AS n', resultType: 'array')]
    public function byAccount(ComputedAccount $user): array;
}

interface ReadQueries
{
    public function inherited(ChildAccount $user): array;
    public function hooked(HookedAccount $user): array;
    public function computed(ComputedAccount $user, bool $skip): array;
    public function dynamic(object $user): array;
    public function magic(MagicAccount $user): array;
    public function nested(User $user, array $groups): array;
}

final class ParameterBindingTest extends TestCase
{
    private const string XML = <<<'XML'
<mapper namespace="Test\Generated\BlogParams" interface="Test\Integration\BlogParams\BlogQueries">
  <resultMap id="PostMap" type="Test\Integration\BlogParams\Post">
    <id property="id" column="id"/>
    <result property="userId" column="user_id"/>
  </resultMap>
  <select id="getPostsByUser" resultMap="PostMap">
    SELECT id, user_id FROM blog_posts WHERE user_id = #{user.id} ORDER BY id
  </select>
  <select id="byGetter" resultType="array">SELECT #{user.id} AS n</select>
  <select id="byOverload" resultType="array">SELECT #{user.id} AS n</select>
  <select id="byNullable" resultType="array">SELECT #{user.id} AS n</select>
  <select id="byId" resultType="array">SELECT #{user.id} AS n, #{id} AS other</select>
  <select id="byPair" resultType="array">SELECT #{user.id} AS n, #{other.id} AS other</select>
</mapper>
XML;

    private array $queries = [];
    private string $dataAccess;

    private function mapper(string $name = 'BlogParams', string $xml = self::XML): object
    {
        $mapping = (new MappingCompiler())->compileXml(str_replace('Generated\BlogParams', 'Generated\\' . $name, $xml));
        $generator = new StubGenerator();
        $generated = $generator->generate($mapping);
        foreach (GenerationPublisher::publish($generated, dirname(__DIR__, 2) . '/var/generated')->paths as $file) {
            if (str_ends_with($file, 'DataAccess.php')) {
                $this->dataAccess = file_get_contents($file);
            }
            require_once $file;
        }

        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE blog_posts (id INTEGER PRIMARY KEY, user_id INTEGER)');
        $db->insert('INSERT INTO blog_posts VALUES (11, 1), (12, 1), (21, 2)');
        $db->setLogger(function (string $kind, string $sql, ?array $params): void {
            $this->queries[] = [$sql, $params];
        });
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $registry = 'Test\Generated\\' . $name . '\\' . $name . 'Registry';
        return $registry::create($clients, new SessionContext());
    }

    public function testObjectArgumentIsReadOnEachCall(): void
    {
        $mapper = $this->mapper();
        $user = new User(1);
        self::assertSame([11, 12], array_column($mapper->getPostsByUser($user), 'id'));
        $user->id = 2;
        self::assertSame([21], array_column($mapper->getPostsByUser($user), 'id'));
        self::assertCount(2, $this->queries);
        foreach ($this->queries as $i => [$sql, $params]) {
            self::assertStringContainsString('WHERE user_id = :user__id', $sql);
            self::assertSame(['user__id' => $i + 1], $params);
        }
        self::assertStringContainsString('$user->id', $this->dataAccess);
        self::assertStringContainsString('$user->getId()', $this->dataAccess);
        self::assertStringNotContainsString('::readKey(', $this->dataAccess);
        self::assertStringNotContainsString('Reflection', $this->dataAccess);
        self::assertSame(2, (int)$mapper->byGetter(new GetterUser(1))[0]['n']);
        $mapper->byId($user, 4);
        $mapper->byPair($user, new User(5));
        self::assertSame(['user__id' => 2, 'id' => 4], $this->queries[3][1]);
        self::assertSame(['user__id' => 2, 'other__id' => 5], $this->queries[4][1]);
    }

    public function testBindingPlanDistinguishesCallbacksFromDirectAccess(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML);
        self::assertTrue($mapping->select('byGetter')->bindings->canInvokeApplication());
        self::assertFalse($mapping->select('byOverload')->bindings->canInvokeApplication());
        self::assertFalse($mapping->select('byPair')->bindings->canInvokeApplication());
    }

    public function testAutomaticGetterMustAcceptZeroArguments(): void
    {
        $this->mapper()->byOverload(new UserWithOverload(2));
        self::assertSame(['user__id' => 2], $this->queries[0][1]);
    }

    public function testAbsentNullableArgumentBindsSqlNull(): void
    {
        $this->mapper()->byNullable(null);
        self::assertSame(['user__id' => null], $this->queries[0][1]);
    }

    public function testImplicitPropertyInTestBindAndSql(): void
    {
        $xml = str_replace('WHERE user_id = #{user.id}', <<<'XML'
<bind name="copy" value="id"/>
<if test="id != null">WHERE user_id = #{id} AND user_id = #{copy}</if>
XML, self::XML);
        $mapper = $this->mapper('ImplicitProperty', $xml);
        self::assertSame([21], array_column($mapper->getPostsByUser(new User(2)), 'id'));
        self::assertSame(['id' => 2, 'copy' => 2], $this->queries[0][1]);
    }

    public static function unknownProperties(): iterable
    {
        yield ['userId', '#{userId}'];
        yield ['user.typo', '#{user.typo}'];
        yield ['user.typo', '<bind name="bad" value="user.typo"/>#{bad}'];
        yield ['user.typo', '#{user.id}<if test="user.typo"> AND 1=1</if>'];
    }

    /** @dataProvider unknownProperties */
    public function testTypoFailsWhenCompilingAKnownClass(string $path, string $sql): void
    {
        $xml = str_replace('= #{user.id}', '= ' . $sql, self::XML);
        try {
            (new MappingCompiler())->compileXml($xml);
            self::fail('An unknown property must not silently bind SQL NULL');
        } catch (MappingException $error) {
            self::assertStringContainsString($path, $error->getMessage());
            self::assertStringContainsString(User::class, $error->getMessage());
            self::assertStringContainsString('getPostsByUser', $error->getMessage());
        }
    }

    public function testAmbiguousImplicitProperty(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Ambiguous property 'id'");
        (new MappingCompiler())->compileXml(str_replace('#{other.id}', '#{id}', self::XML));
    }

    public function testAttributesXmlAndHybridResolveTheSameInputWithoutCallingIt(): void
    {
        $compiler = new MappingCompiler();
        $open = '<mapper namespace="Test\Generated\BlogParams">';
        $select = '<select id="byAccount" resultType="array">SELECT #{id} AS n</select>';
        $definition = new Mapper('Test\Generated\BlogParams');
        ComputedAccount::$calls = 0;
        $xml = $compiler->compileXml($open . $select . '</mapper>', AttributeQueries::class);
        foreach ([
            $xml, $compiler->compileAttributes(AttributeQueries::class),
            $compiler->compileXml($open . '</mapper>', AttributeQueries::class, hybrid: $definition),
        ] as $mapping) {
            self::assertEquals($xml->select('byAccount')->bindings, $mapping->select('byAccount')->bindings);
            $report = StatementExplanation::describe($mapping, 'byAccount');
            self::assertSame('id', $report['inputs'][0]['path']);
            self::assertSame('user', $report['inputs'][0]['root']);
            self::assertSame('getId', $report['inputs'][0]['method']);
            self::assertStringContainsString('$user->getId()', implode('', (new StubGenerator())->generate($mapping)->all()));
        }
        self::assertSame(0, ComputedAccount::$calls);

        $properties = '<propertyMap id="Props" type="' . ComputedAccount::class . '">'
            . '<property name="id" access="method" method="number"/></propertyMap>';
        $hybrid = $compiler->compileXml($open . $properties . '</mapper>', AttributeQueries::class, hybrid: $definition);
        self::assertSame('number', $hybrid->statement('byAccount')->bindings->input('id')->read->method);
        self::assertStringContainsString('$user->number()', implode('', (new StubGenerator())->generate($hybrid)->all()));
    }

    public static function invalidGetters(): iterable
    {
        yield 'requires argument' => [UserWithOverload::class, 'getId'];
        yield 'static method' => [ComputedAccount::class, 'getStaticId'];
        yield 'missing' => [ComputedAccount::class, 'absent'];
    }

    /** @dataProvider invalidGetters */
    public function testExplicitGetterMustBeCallable(string $class, string $method): void
    {
        $map = '<propertyMap id="Props" type="' . $class . '">'
            . '<property name="id" access="method" method="' . $method . '"/></propertyMap>';
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($class . '::' . $method);
        if ($class === UserWithOverload::class) {
            (new MappingCompiler())->compileXml(str_replace('</mapper>', $map . '</mapper>', self::XML));
        } else {
            (new MappingCompiler())->compileXml(
                '<mapper namespace="Test\Generated\BlogParams">' . $map . '</mapper>',
                AttributeQueries::class, hybrid: new Mapper('Test\Generated\BlogParams'),
            );
        }
    }

    public function testMemberAccessShortCircuitAndLexicalScopeAtRuntime(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Generated\BlogParams" interface="Test\Integration\BlogParams\ReadQueries">
  <select id="inherited" resultType="array">SELECT #{user.id} AS n</select>
  <select id="hooked" resultType="array">SELECT #{user.id} AS n</select>
  <select id="computed" resultType="array">
    <bind name="label" value="'it''s $user->id'"/>
    SELECT #{label} AS label <if test="skip or user.id > 0">, 1 AS ok</if>
  </select>
  <select id="dynamic" resultType="array">SELECT #{user.id} AS n</select>
  <select id="magic" resultType="array">SELECT #{user.id} AS n</select>
  <select id="nested" resultType="array">
    SELECT #{id} AS n
    <foreach collection="groups" item="group" open=" UNION ALL " separator=" UNION ALL ">
      <foreach collection="group" item="id" index="i" separator=" UNION ALL ">
        <bind name="local" value="id"/>
        <if test="i >= 0 and local > 0">SELECT #{local}</if>
      </foreach>
    </foreach>
    UNION ALL SELECT #{id}
  </select>
</mapper>
XML;
        $mapper = $this->mapper('ReadInputs', $xml);
        self::assertSame(6, $mapper->inherited(new ChildAccount(6))[0]['n']);
        self::assertSame(8, $mapper->hooked(new HookedAccount())[0]['n']);
        ComputedAccount::$calls = 0;
        $account = new ComputedAccount();
        self::assertSame("it's \$user->id", $mapper->computed($account, true)[0]['label']);
        self::assertSame(0, ComputedAccount::$calls);
        self::assertSame(1, $mapper->computed($account, false)[0]['ok']);
        self::assertSame(1, ComputedAccount::$calls);
        self::assertSame([7, 10, 11, 12, 7], array_column($mapper->nested(new User(7), [[10, 11], [12]]), 'n'));
        self::assertSame(14, $mapper->magic(new MagicAccount())[0]['n']);
        self::assertSame(18, $mapper->dynamic(new UserWithOverload(18))[0]['n']);
        self::assertNull($mapper->dynamic((object)['id' => null])[0]['n']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Property 'id' not found");
        $mapper->dynamic(new \stdClass());
    }

    public function testColumnCannotBePassedAsUser(): void
    {
        $xml = str_replace('</mapper>', <<<'XML'
<resultMap id="UserMap" type="Test\Integration\BlogParams\User">
  <id property="id" column="id"/>
  <collection property="posts" column="id" select="getPostsByUser"/>
</resultMap>
</mapper>
XML, self::XML);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Relation select 'getPostsByUser' parameter 'user' must accept a scalar column");
        (new MappingCompiler())->compileXml($xml);
    }

    public function testInterfaceCanLeaveAnExplicitMethodToItsImplementation(): void
    {
        $mapper = $this->mapper('ContractGetter', <<<'XML'
<mapper namespace="Test\Generated\BlogParams" interface="Test\Integration\BlogParams\ContractQueries">
  <propertyMap id="Account" type="Test\Integration\BlogParams\AccountContract">
    <property name="id" access="method" method="number"/>
  </propertyMap>
  <select id="read" resultType="array">SELECT #{user.id} AS n</select>
</mapper>
XML);
        self::assertSame(19, $mapper->read(new ComputedAccount())[0]['n']);
        self::assertStringContainsString('$user->number()', $this->dataAccess);
    }

    public function testExplicitGetterKeepsItsNameWhenHandledByMagicCall(): void
    {
        $mapper = $this->mapper('MagicGetter', <<<'XML'
<mapper namespace="Test\Generated\BlogParams" interface="Test\Integration\BlogParams\MagicQueries">
  <resultMap id="Account" type="Test\Integration\BlogParams\MagicMethods">
    <id property="id" column="id" readAccess="getter" getter="customerNumber"/>
  </resultMap>
  <select id="read" resultType="array">SELECT #{user.id} AS n</select>
</mapper>
XML);
        self::assertSame(47, $mapper->read(new MagicMethods())[0]['n']);
        self::assertStringContainsString('$user->customerNumber()', $this->dataAccess);
    }

    public function testSelectKeyUsesOnlyItsDeclaredRecipientAsOutput(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Generated\BlogParams" interface="Test\Integration\BlogParams\CreateQueries">
  <insert id="add">
    INSERT INTO blog_posts (user_id) VALUES (#{source.id})
    <selectKey order="AFTER" resultType="int" keyProperty="user.id">
      SELECT last_insert_rowid()
    </selectKey>
  </insert>
</mapper>
XML;
        $mapper = $this->mapper('KeyRecipient', $xml);
        $target = new User(0);
        $source = new User(36);
        self::assertSame(22, $mapper->add($target, $source));
        self::assertSame(22, $target->id);
        self::assertSame(36, $source->id);
        self::assertSame(['source__id' => 36], $this->queries[0][1]);

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Interface parameters not used in SQL for add: source');
        (new MappingCompiler())->compileXml(str_replace('#{source.id}', '1', $xml));
    }

    public function testTypedAndDynamicInputsUseTheSameDefaultPropertyMap(): void
    {
        $mapper = $this->mapper('DefaultProperties', <<<'XML'
<mapper namespace="Test\Generated\BlogParams" interface="Test\Integration\BlogParams\MappedQueries">
  <propertyMap id="Numbers" type="Test\Integration\BlogParams\ComputedAccount">
    <property name="id" access="method" method="number"/>
  </propertyMap>
  <propertyMap id="Ids" type="Test\Integration\BlogParams\ComputedAccount">
    <property name="id" access="method" method="getId"/>
  </propertyMap>
  <select id="typed" resultType="array">SELECT #{user.id} AS n</select>
  <select id="dynamic" resultType="array">SELECT #{user.id} AS n</select>
</mapper>
XML);
        $account = new ComputedAccount();
        self::assertSame(19, $mapper->typed($account)[0]['n']);
        self::assertSame(19, $mapper->dynamic($account)[0]['n']);
        self::assertStringContainsString('$user->number()', $this->dataAccess);
    }
}
