<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Analysis\SqlTree;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlDocument;
use Archetype\Codegen\Parser\SqlFragmentCatalog;
use Archetype\Codegen\Parser\SqlNodeBuilder;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class CodegenSqlIncludeTest extends TestCase
{
    /** @dataProvider fragmentUses */
    public function testSharedDefinitionsAreReadOnceEvenWhenUnused(bool $used): void
    {
        $root = MapperXmlDocument::root(<<<'XML'
            <mapper namespace="Orders">
              <sql id="both"><include refid="left"/><include refid="right"/></sql>
              <sql id="left"><include refid="pair"/></sql>
              <sql id="right"><include refid="pair"/></sql>
              <sql id="pair"><include refid="0"/><include refid="0"/></sql>
              <sql id="0"><if test="flag"> + #{value}</if></sql>
              <select id="sum">SELECT 1<include refid="both"/></select>
            </mapper>
            XML);
        $root->ownerDocument->registerNodeClass(\DOMElement::class, CountingFragmentElement::class);
        $children = MapperXmlDocument::elements($root);
        $builder = new SqlNodeBuilder(new SqlFragmentCatalog($children));
        CountingFragmentElement::$reads = [];
        if ($used) {
            $nodes = $builder->buildSqlNodes(end($children));
            self::assertCount(5, $nodes);
        }
        $builder->validateUnusedFragments();
        self::assertSame($used ? 7 : 6, CountingFragmentElement::$reads['refid']);
        self::assertSame(1, CountingFragmentElement::$reads['test']);
    }

    public static function fragmentUses(): iterable
    {
        yield 'active' => [true];
        yield 'unused' => [false];
    }

    /** @dataProvider fragmentUses */
    public function testRepeatedConditionalLoopsAreParsedOnceAndGetSeparateScopes(bool $used): void
    {
        $root = MapperXmlDocument::root(<<<'XML'
            <mapper namespace="Orders">
              <sql id="both"><if test="flag"><include refid="arm"/><include refid="arm"/></if></sql>
              <sql id="arm">
                <choose>
                  <when test="flag"><trim prefix="(" suffix=")"><include refid="loop"/></trim></when>
                  <otherwise><include refid="loop"/></otherwise>
                </choose>
              </sql>
              <sql id="loop"><foreach collection="groups" item="ids"><foreach collection="ids" item="id">#{id}</foreach></foreach></sql>
              <select id="read">SELECT 1<include refid="both"/><include refid="both"/></select>
            </mapper>
            XML);
        $root->ownerDocument->registerNodeClass(\DOMElement::class, CountingFragmentElement::class);
        $children = MapperXmlDocument::elements($root);
        $builder = new SqlNodeBuilder(new SqlFragmentCatalog($children));
        CountingFragmentElement::$reads = [];
        if (!$used) {
            $builder->validateUnusedFragments();
            self::assertSame(4, CountingFragmentElement::$reads['refid']);
        }
        $scopes = [];
        foreach (SqlTree::nodes($builder->buildSqlNodes(end($children))) as $node) {
            if ($node instanceof SqlForeachNode) {
                $scopes[] = $node->scope;
            }
        }
        sort($scopes);
        self::assertSame(range(1, 16), $scopes);
        $builder->validateUnusedFragments();
        self::assertSame(2, CountingFragmentElement::$reads['collection']);
        self::assertSame(2, CountingFragmentElement::$reads['test']);
        self::assertSame(6, CountingFragmentElement::$reads['refid']);
    }

    /** @dataProvider fragmentUses */
    public function testCycleThroughAConditionalKeepsTheActivePathAndClosingEdge(bool $used): void
    {
        $select = $used ? '<select id="read" resultType="array">SELECT 1 <include refid="root"/></select>' : '';
        try {
            (new MappingCompiler())->compileXml(<<<XML
                <mapper namespace="Orders">
                  <sql id="root"><include refid="leaf"/><include refid="outer"/></sql>
                  <sql id="leaf"> + 1</sql>
                  <sql id="outer"><include refid="leaf"/><include refid="0"/></sql>
                  <sql id="0"><if test="flag">
                    <include refid="outer"/>
                  </if></sql>
                  {$select}
                </mapper>
                XML);
            self::fail('Expected a circular reference');
        } catch (MappingException $error) {
            self::assertStringContainsString('Circular <include> reference: root -> outer -> 0 -> outer', $error->getMessage());
            self::assertSame('0', $error->fragmentId);
            self::assertSame($used ? 'read' : null, $error->statementId);
            self::assertSame(6, $error->xmlLine);
            self::assertSame(1, $error->lineOffset);
        }
    }

    public function testTheSameDefinitionCanBeQuotedThenBoundThenInvalidAtAnInstruction(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Orders">
              <sql id="value">#{id}</sql>
              <sql id="alias"><include refid="value"/></sql>
              <select id="read" resultType="array">SELECT '<include refid="alias"/>' AS literal, <include refid="alias"/> AS number</select>
            </mapper>
            XML;
        $compiler = new MappingCompiler();
        $variant = $compiler->compileXml($xml)->statement('read')->sql->primary;
        self::assertSame("SELECT '#{id}' AS literal, :id AS number", $variant->sql);
        self::assertSame(['id' => 'id'], $variant->bindings);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('boundary');
        $compiler->compileXml(str_replace(' AS number', '<if test="flag">suffix</if> AS number', $xml));
    }

    public function testUnusedNumericFragmentKeepsItsIdentifierInErrors(): void
    {
        try {
            (new MappingCompiler())->compileXml(
                '<mapper namespace="Test\Split"><sql id="0"><include refid="missing"/></sql></mapper>'
            );
            self::fail('Expected an invalid fragment reference.');
        } catch (MappingException $error) {
            self::assertSame('0', $error->fragmentId);
            self::assertStringContainsString('missing', $error->getMessage());
        }
    }

    public function testNestedCommentAndParameterCanCrossStaticXmlBoundaries(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Split">
  <sql id="inner">* inner */ #{ghost} *</sql>
  <select id="find" resultType="array">SELECT 5 /<!-- split -->* outer <![CDATA[/]]><include refid="inner"/>/ + #<!-- split -->{n}</select>
</mapper>
XML;
        $compiler = new MappingCompiler();
        $variant = $compiler->compileXml($xml, dialect: SqlDialect::PgSql)->statement('find')->sql->primary;
        self::assertSame('SELECT 5 /* outer /* inner */ #{ghost} */ + :n', $variant->sql);
        self::assertSame(['n' => 'n'], $variant->bindings);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('--dialect pg');
        $compiler->compileXml($xml);
    }

    public function testNestedCommentCannotCrossADynamicTag(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Split">
  <sql id="open">/* outer /* inner */</sql>
  <select id="read" resultType="array">SELECT 5 <include refid="open"/><if test="flag"> + 1</if> */</select>
</mapper>
XML;
        try {
            (new MappingCompiler())->compileXml($xml, dialect: SqlDialect::PgSql);
            self::fail('Expected an unfinished outer comment');
        } catch (MappingException $error) {
            self::assertSame('read', $error->statementId);
            self::assertSame('open', $error->fragmentId);
            self::assertSame(2, $error->xmlLine);
            self::assertStringContainsString('dynamic tag boundary', $error->getMessage());
        }
    }

    /** @return iterable<string, array{0:string, 1:string, 2?:SqlDialect}> */
    public static function splitSql(): iterable
    {
        yield 'quoted' => ["'a<!-- split -->#{p}'", "'a#{p}'"];
        yield 'CDATA' => ["'a<![CDATA[#{p}]]>'", "'a#{p}'"];
        yield 'nested' => ['\'a<include refid="outer"/>\'', "'a#{p}'"];
        yield 'identifier' => ['"a<!-- split -->${p}"', '"a${p}"'];
        yield 'backtick' => ['`a<include refid="outer"/>`', '`a#{p}`'];
        yield 'dollar quoted' => ['$ta<!-- split -->g$a<!-- split -->#{p}$tag$', '$tag$a#{p}$tag$', SqlDialect::PgSql];
        yield 'comment' => ['1 /<!-- split -->* <include refid="outer"/> */', '1 /* #{p} */'];
        yield 'line comment' => ["1 -- skip <!-- split -->#{p}\n", '1 '];
        yield 'spaces' => ["'a <!-- split -->  #{p}'", "'a   #{p}'"];
        yield 'doubled quote' => ["'a'<!-- split -->'#{p}'", "'a''#{p}'"];
        yield 'split opening token' => ['#<!-- split -->{value}', ':value'];
    }

    /** @dataProvider splitSql */
    public function testXmlBoundariesDoNotChangeTheSqlLexer(string $expr, string $expected, ?SqlDialect $dialect = null): void
    {
        $xml = <<<XML
<mapper namespace="Test\Split">
  <sql id="outer"><include refid="inner"/></sql>
  <sql id="inner">#{p}</sql>
  <select id="find" resultType="array">SELECT {$expr}, #{value}</select>
</mapper>
XML;
        $statement = (new MappingCompiler())->compileXml($xml, dialect: $dialect)->mapper->getStatement('find');
        self::assertSame("SELECT {$expected}, :value", $statement->sql);
        self::assertSame(['value'], $statement->inputs->params);
        self::assertSame([], $statement->inputs->textParams);
    }

    /** @return iterable<string, array{0:string, 1?:SqlDialect}> */
    public static function ambiguousBranches(): iterable
    {
        yield 'quote across if' => ['\'a<if test="flag">#{p}</if>\''];
        yield 'opening quote in branch' => ['<choose><when test="flag">\'</when></choose>#{p}\''];
        yield 'identifier in loop' => ['<foreach collection="ids" item="id">"#{id}</foreach>'];
        yield 'dollar quote across bind' => ['$q$<bind name="n" value="1"/>#{n}$q$', SqlDialect::PgSql];
        yield 'block comment' => ['/* <if test="flag">#{p}</if> */'];
        yield 'unclosed quote after if' => ['1 <if test="flag"> + 2</if>, \'broken #{p}'];
        yield 'line comment across if' => ['1 -- comment <if test="flag"> + #{p}</if>'];
    }

    /** @dataProvider ambiguousBranches */
    public function testDynamicBranchCannotSplitAQuotedSpan(string $expr, ?SqlDialect $dialect = null): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Unclosed SQL quote or comment');
        (new MappingCompiler())->validateXml('<mapper namespace="Test\Split">'
            . '<select id="find" resultType="array">SELECT ' . $expr . '</select></mapper>', dialect: $dialect);
    }

    public function testInvalidPlaceholderAfterQuotedTextKeepsItsFragmentOrigin(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Split">
  <sql id="good">#{broken path}</sql>
  <sql id="bad"> + #{broken path}</sql>
  <select id="find" resultType="array">
    SELECT '<include refid="good"/>' <include refid="bad"/> AS value
  </select>
</mapper>
XML;
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('in <sql id="bad"> in <select id="find">');
        (new MappingCompiler())->validateXml($xml);
    }

    public function testSqlIncludeIsExpanded(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-include.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('getUser');
        $this->assertNotNull($statement);

        $normalized = $this->normalizeSql($statement->sql);
        $this->assertSame(
            'SELECT id, username, uuid FROM users WHERE id = :id',
            $normalized
        );
    }

    public function testSqlIncludeUnknownRefidFails(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/include/include-missing.xml');

        $this->assertFileExists($path);
        $this->expectException(\Archetype\Codegen\MappingException::class);
        $parser->validateFile($path);
    }

    public function testSqlIncludeCycleFails(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/include/include-cycle.xml');

        $this->assertFileExists($path);
        $this->expectException(\Archetype\Codegen\MappingException::class);
        $parser->validateFile($path);
    }

    public function testNestedSqlIncludeIsExpanded(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/include/include-nested.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('getUser');
        $this->assertNotNull($statement);
        $this->assertSame(
            'SELECT id, username, uuid FROM users WHERE id = :id',
            $statement->sql
        );
    }

    public function testSqlWhitespaceIsNormalized(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/sql/sql-formatting.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('getUser');
        $this->assertNotNull($statement);
        $this->assertSame(
            "SELECT 'a  b' AS val, id FROM users WHERE id = :id",
            $statement->sql
        );
    }

    private function normalizeSql(string $sql): string
    {
        return trim(preg_replace('/\\s+/', ' ', $sql) ?? $sql);
    }
}

/** Count reads of the actual DOM instead of timing the parser or adding production counters. */
final class CountingFragmentElement extends \DOMElement
{
    public static array $reads = [];

    public function getAttribute(string $qualifiedName): string
    {
        self::$reads[$qualifiedName] = (self::$reads[$qualifiedName] ?? 0) + 1;
        return parent::getAttribute($qualifiedName);
    }
}
