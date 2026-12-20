<?php
declare(strict_types=1);

namespace Test\Integration\MethodScope;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;
use PHPUnit\Framework\TestCase;
use Test\Generated\AttributeNames\AttributeNamesRegistry;
use Test\Generated\AttributeNames\AttributeNamesRepository;
use Test\Generated\ImplicitNames\ImplicitNamesRegistry;
use Test\Generated\LocalNames\LocalNamesRegistry;
use Test\Generated\LocalNames\LocalNamesRepository;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

interface Queries
{
    public function neutral(int &$id): int;
    public function query(int &$sql = 7): int;
    public function connection(int &$client): int;
    public function scalar(int &$value): int;
    public function repeated(int &$sql, int &$_sql, int &$__sql, int &$__arg1): int;
    public function nested(array &$items1, int &$parts, int &$bind, int &$__item1, int &$k, int &$v): int;
    public function numbers(int &$data, int &$items, int &$row, int &$value): array;
    public function variants(int &$__syntax, int &$bind): int;
    public function values(int &...$parts): iterable;
}

#[Mapper('Test\Generated\AttributeNames')]
interface AttributeQueries
{
    #[Select('SELECT #{sql} + #{client}', resultType: 'int')]
    public function sum(int &$sql, int &$client): int;
}

final class GeneratedMethodScopeTest extends TestCase
{
    private const string XML = <<<'XML'
<mapper namespace="Test\Generated\LocalNames" interface="Test\Integration\MethodScope\Queries">
  <select id="neutral" resultType="int">SELECT #{id} + 1</select>
  <select id="query" resultType="int">SELECT #{sql} + 1</select>
  <select id="connection" resultType="int">SELECT #{client} + 1</select>
  <select id="scalar" resultType="int">SELECT #{value} + 1</select>
  <select id="repeated" resultType="int">SELECT #{sql} + #{_sql} + #{__sql} + #{__arg1}</select>
  <select id="nested" resultType="int">
    <bind name="client" value="parts"/>
    SELECT
    <foreach collection="items1" item="group" index="i" separator=" + " empty="error">
      <foreach collection="group" item="n" index="j" separator=" + ">
        <bind name="sql" value="n"/>
        #{sql} + #{i} + #{j}
      </foreach>
    </foreach>
    + #{client} + #{bind} + #{__item1} + #{k} + #{v}
  </select>
  <select id="numbers" resultType="int">
    SELECT #{data} UNION ALL SELECT #{items} UNION ALL SELECT #{row} UNION ALL SELECT #{value}
  </select>
  <select id="variants" resultType="int">
    SELECT #{__syntax} --2 + #{bind}
    <if test="bind != null"> + #{bind}</if>
  </select>
  <select id="values" resultType="int" stream="true">
    <foreach collection="parts" item="n" separator=" UNION ALL ">SELECT #{n}</foreach>
  </select>
</mapper>
XML;

    private Queries $repo;
    private array $calls = [];

    public static function setUpBeforeClass(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML);
        $generator = new StubGenerator();
        GeneratedClasses::load($generator->generate($mapping));
    }

    protected function setUp(): void
    {
        $client = new PdoClient(new SqliteAccess([]), function (string $kind, string $sql, ?array $params): void {
            $this->calls[] = [$sql, $params];
        });
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $this->repo = new LocalNamesRepository(LocalNamesRegistry::create($clients, new SessionContext()));
    }

    public static function scalarMethods(): iterable
    {
        yield 'id' => ['neutral'];
        yield 'sql' => ['query'];
        yield 'client' => ['connection'];
        yield 'value' => ['scalar'];
    }

    /** @dataProvider scalarMethods */
    public function testScalarReadPreservesCallerVariable(string $method): void
    {
        $argument = 7;
        self::assertSame(8, $this->repo->{$method}($argument));
        self::assertSame(7, $argument);
    }

    public function testTypedPropertyNamedArgumentsAndDefault(): void
    {
        $input = new class {
            public int $number = 7;
        };
        self::assertSame(8, $this->repo->query());
        self::assertSame(8, $this->repo->query(sql: $input->number));
        self::assertSame(7, $input->number);
        $a = 1;
        $b = 2;
        $c = 3;
        self::assertSame(13, $this->repo->repeated(__arg1: $c, sql: $input->number, __sql: $b, _sql: $a));
        self::assertSame([7, 1, 2, 3], [$input->number, $a, $b, $c]);
    }

    public function testLoopLocalsDoNotLeakIntoLaterBindingsOrCallerReferences(): void
    {
        $groups = [[2, 3], [4]];
        $a = 5;
        $b = 6;
        $c = 7;
        $d = 8;
        $e = 9;
        self::assertSame(46, $this->repo->nested($groups, $a, $b, $c, $d, $e));
        self::assertSame([[2, 3], [4]], $groups);
        self::assertSame([5, 6, 7, 8, 9], [$a, $b, $c, $d, $e]);
        self::assertSame(['client' => 5, 'bind' => 6, 'p__item1' => 7, 'k' => 8, 'v' => 9],
            array_slice($this->calls[0][1], -5, preserve_keys: true));

        $groups = [];
        try {
            $this->repo->nested($groups, $a, $b, $c, $d, $e);
            self::fail('Expected an empty collection error');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Empty collection', $error->getMessage());
        }
        self::assertSame([[], 5, 6, 7, 8, 9], [$groups, $a, $b, $c, $d, $e]);
        self::assertCount(1, $this->calls);
    }

    public function testScalarCollectionsAndVariadicStreamsPreserveInputs(): void
    {
        $a = 7;
        $b = 3;
        $c = 0;
        $d = 9;
        self::assertSame([7, 3, 0, 9], $this->repo->numbers($a, $b, $c, $d));
        self::assertSame([7, 3, 0, 9], [$a, $b, $c, $d]);
        self::assertSame([9, 3], iterator_to_array($this->repo->values($d, $b)));
        self::assertSame([9, 3], [$d, $b]);
    }

    public function testDialectChoiceAndBindingsUseDifferentLocalsFromInputs(): void
    {
        $syntax = 11;
        $bind = 2;
        self::assertSame(13, $this->repo->variants($syntax, $bind));
        self::assertSame([11, 2], [$syntax, $bind]);
        self::assertSame(['p__syntax' => 11, 'bind' => 2], $this->calls[0][1]);
    }

    public function testNamesAreResolvedOnceAtGenerationTime(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML);
        $generator = new StubGenerator();
        $files = $generator->generate($mapping)->all();
        self::assertSame($files, $generator->generate($mapping)->all());
        $php = implode("\n", $files);
        self::assertStringNotContainsString('Archetype\Codegen\Generator', $php);
        self::assertStringNotContainsString('$__arg1 = ', $php);
        self::assertStringContainsString("['sql' => \$sql]", $php);
        self::assertStringContainsString("['id' => \$id]", $php);
    }

    public function testAttributesAndImplicitXmlArgumentsKeepTheirDeclaredNames(): void
    {
        $compiler = new MappingCompiler();
        $implicit = $compiler->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\ImplicitNames">
              <select id="sum" resultType="int">
                <bind name="sql" value="client"/>
                SELECT #{sql} + #{bind} + #{__arg1}
              </select>
            </mapper>
            XML);
        $generator = new StubGenerator();
        foreach ([$implicit, $compiler->compileAttributes(AttributeQueries::class)] as $mapping) {
            $generated = $generator->generate($mapping);
            $files = $generated->all();
            self::assertSame($files, $generator->generate($mapping)->all());
            GeneratedClasses::load($generated);
        }

        $clients = new ClientRegistry();
        $clients->register('default', static fn() => new PdoClient(new SqliteAccess([])));
        $mapper = ImplicitNamesRegistry::create($clients, new SessionContext());
        self::assertSame(8, $mapper->sum(bind: 2, __arg1: 3, client: 3));
        $repo = new AttributeNamesRepository(AttributeNamesRegistry::create($clients, new SessionContext()));
        $left = 3;
        $right = 5;
        self::assertSame(8, $repo->sum(client: $right, sql: $left));
        self::assertSame([3, 5], [$left, $right]);
    }
}
