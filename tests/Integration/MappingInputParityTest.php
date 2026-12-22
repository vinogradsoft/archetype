<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;
use Archetype\Mapping\Update;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

interface NumericClientWrites
{
    #[Update('UPDATE counters SET n = n + 10', client: '0')]
    public function addTen(): int;

    public function addOne(): int;
}

#[Mapper('Test\Generated\Readings', client: 'primary')]
interface ReadingQueries
{
    #[Select("SELECT id, '<if>' AS marker FROM samples WHERE id < #{limit} AND (mask & #{mask}) = 1 ORDER BY id", client: 'replica')]
    public function flagged(int $mask, int $limit): array;

    #[Select(<<<'SQL'
SELECT id FROM samples
<where>
  <if test="ids != null">AND id IN
    <foreach collection="ids" open="(" close=")" separator="," empty="null">#{item}</foreach>
  </if>
  <choose>
    <when test="id != null">AND id = #{id}</when>
    <otherwise>AND id >= 0</otherwise>
  </choose>
</where>
ORDER BY id
SQL)]
    public function filtered(?int $id, ?array $ids): array;

    #[Update(<<<'SQL'
<bind name="clean" value="trim(label)"/>
UPDATE samples <set>label = #{clean},</set>
<trim prefix="WHERE" prefixOverrides="AND">AND id = #{id}</trim>
SQL)]
    public function rename(int $id, string $label): int;

    #[Select('SELECT label FROM samples WHERE id = #{id}')]
    public function label(int $id): string;
}

#[Mapper('Test\Generated\QuotedRead')]
interface PostgresQuotedRead
{
    public const string SQL = 'SELECT $note$<if> & $note$ AS marker, #{id} AS id /* outer /* inner */ <where> */';

    #[Select(self::SQL)]
    public function read(int $id): array;
}

#[Mapper('Test\Generated\QuotedRead')]
interface MysqlQuotedRead
{
    public const string SQL = "SELECT #{id} AS id # <choose> &\n";

    #[Select(self::SQL)]
    public function read(int $id): array;
}

#[Mapper('Test\Generated\QuotedRead')]
interface SqliteQuotedRead
{
    public const string SQL = 'SELECT #{id} AS [<where>]';

    #[Select(self::SQL)]
    public function read(int $id): array;
}

final class MappingInputParityTest extends TestCase
{
    private const string XML = <<<'XML'
<mapper namespace="Test\Generated\Readings" interface="Test\Integration\ReadingQueries">
  <select id="flagged" resultType="array" client="replica">SELECT id, '&lt;if&gt;' AS marker FROM samples WHERE id &lt; #{limit} AND (mask &amp; #{mask}) = 1 ORDER BY id</select>
  <select id="filtered" resultType="array" client="primary">SELECT id FROM samples
<where>
  <if test="ids != null">AND id IN
    <foreach collection="ids" open="(" close=")" separator="," empty="null">#{item}</foreach>
  </if>
  <choose>
    <when test="id != null">AND id = #{id}</when>
    <otherwise>AND id >= 0</otherwise>
  </choose>
</where>
ORDER BY id</select>
  <update id="rename" client="primary"><bind name="clean" value="trim(label)"/>
UPDATE samples <set>label = #{clean},</set>
<trim prefix="WHERE" prefixOverrides="AND">AND id = #{id}</trim></update>
  <select id="label" resultType="string" client="primary">SELECT label FROM samples WHERE id = #{id}</select>
</mapper>
XML;

    public static function dialects(): iterable
    {
        yield 'auto' => [null];
        foreach (SqlDialect::cases() as $dialect) {
            yield $dialect->value => [$dialect];
        }
    }

    /** @dataProvider dialects */
    public function testEquivalentInputsProduceTheSameReadAndWritePlans(?SqlDialect $dialect): void
    {
        $compiler = new MappingCompiler();
        $xml = $compiler->compileXml(self::XML, dialect: $dialect);
        $attributes = $compiler->compileAttributes(ReadingQueries::class, $dialect);
        self::assertSame($xml->mapper->getNamespace(), $attributes->mapper->getNamespace());
        self::assertEquals($xml->symbols, $attributes->symbols);
        self::assertSame(['mask', 'limit'], $attributes->select('flagged')->parameterOrder);
        self::assertSame('replica', $attributes->select('flagged')->client);
        self::assertSame('primary', $attributes->dml('rename')->client);
        self::assertSame('string', $attributes->select('label')->options->resultType);
        foreach ($xml->statements as $id => $expected) {
            $actual = $attributes->statement($id);
            self::assertSame($expected->kind, $actual->kind);
            self::assertSame($expected->client, $actual->client);
            self::assertSame($expected->returnType, $actual->returnType);
            self::assertSame($expected->parameterOrder, $actual->parameterOrder);
            self::assertEquals($expected->bindings, $actual->bindings);
            self::assertEquals($expected->sql, $actual->sql);
        }
        $generator = new StubGenerator();
        self::assertSame($generator->generate($xml)->all(), $generator->generate($attributes)->all());
    }

    public static function dialectQuotes(): iterable
    {
        yield [SqlDialect::PgSql, PostgresQuotedRead::class];
        yield [SqlDialect::MySql, MysqlQuotedRead::class];
        yield [SqlDialect::MariaDb, MysqlQuotedRead::class];
        yield [SqlDialect::Sqlite, SqliteQuotedRead::class];
    }

    /** @dataProvider dialectQuotes */
    public function testLiteralTagsAndCommentsStayStaticInTheSelectedDialect(SqlDialect $dialect, string $interface): void
    {
        $compiler = new MappingCompiler();
        $xml = '<mapper namespace="Test\Generated\QuotedRead"><select id="read" resultType="array">'
            . htmlspecialchars($interface::SQL, ENT_XML1) . '</select></mapper>';
        $expected = $compiler->compileXml($xml, $interface, dialect: $dialect)->select('read');
        $actual = $compiler->compileAttributes($interface, $dialect)->select('read');
        self::assertNull($actual->sql->primary->nodes);
        self::assertSame(['id' => 'id'], $actual->sql->primary->bindings);
        self::assertEquals($expected->sql, $actual->sql);
    }

    public function testZeroClientNameIsRetainedForXmlAndAttributeWrites(): void
    {
        $mapping = (new MappingCompiler())->compileXml(
            '<mapper namespace="Test\Generated\NumericClient"><update id="addOne" client="0">UPDATE counters SET n = n + 1</update></mapper>',
            NumericClientWrites::class,
            hybrid: new Mapper('Test\Generated\NumericClient'),
        );
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        foreach (['default', '0'] as $name) {
            $db = new PdoClient(new SqliteAccess([]));
            $db->update('CREATE TABLE counters(n INTEGER)');
            $db->insert('INSERT INTO counters VALUES (0)');
            $clients->register($name, static fn() => $db);
        }
        $mapper = $mapping->symbols->registry::create($clients, new SessionContext());
        self::assertSame(1, $mapper->addOne());
        self::assertSame(1, $mapper->addTen());
        self::assertSame(0, $clients->get('default')->select('SELECT n FROM counters')[0]['n']);
        self::assertSame(11, $clients->get('0')->select('SELECT n FROM counters')[0]['n']);
    }

    public function testBothGeneratedRepositoriesExecuteTheSameSqlAndBindings(): void
    {
        $compiler = new MappingCompiler();
        // Load both implementations in this process without redeclaring the generated classes.
        $xml = str_replace('Test\Generated\Readings', 'Test\Generated\XmlReadings', self::XML);
        $expected = $this->execute($compiler->compileXml($xml, dialect: SqlDialect::Sqlite));
        $actual = $this->execute($compiler->compileAttributes(ReadingQueries::class, SqlDialect::Sqlite));
        self::assertSame($expected, $actual);
        self::assertCount(7, $actual);
        self::assertSame(['limit' => 2, 'mask' => 1], $actual[0][2]);
        self::assertStringContainsString('IN (NULL)', $actual[3][1]);
        self::assertSame(['clean' => 'new', 'id' => 0], $actual[5][2]);
    }

    private function execute(CompiledMapping $mapping): array
    {
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE samples(id INTEGER PRIMARY KEY, mask INTEGER, label TEXT)');
        $db->insert("INSERT INTO samples VALUES (0, 1, 'a'), (1, 2, 'b'), (2, 1, 'c')");
        $calls = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $bindings) use (&$calls): void {
            $calls[] = [$kind, $sql, $bindings];
        });
        $clients = new ClientRegistry();
        $clients->register('primary', static fn() => $db);
        $clients->register('replica', static fn() => $db);
        $queries = new ($mapping->symbols->repository)($mapping->symbols->registry::create($clients, new SessionContext()));
        self::assertSame([['id' => 0, 'marker' => '<if>']], $queries->flagged(1, 2));
        self::assertSame([0, 1, 2], array_column($queries->filtered(null, null), 'id'));
        self::assertSame([0], array_column($queries->filtered(0, [0, 1]), 'id'));
        self::assertSame([], $queries->filtered(null, []));
        self::assertSame([1, 2], array_column($queries->filtered(null, [2, 1]), 'id'));
        self::assertSame(1, $queries->rename(0, ' new '));
        self::assertSame('new', $queries->label(0));
        return $calls;
    }
}
