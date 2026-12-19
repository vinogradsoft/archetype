<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenSqlIncludeTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function splitSql(): iterable
    {
        yield 'quoted' => ["'a<!-- split -->#{p}'", "'a#{p}'"];
        yield 'CDATA' => ["'a<![CDATA[#{p}]]>'", "'a#{p}'"];
        yield 'nested' => ['\'a<include refid="outer"/>\'', "'a#{p}'"];
        yield 'identifier' => ['"a<!-- split -->${p}"', '"a${p}"'];
        yield 'backtick' => ['`a<include refid="outer"/>`', '`a#{p}`'];
        yield 'dollar quoted' => ['$ta<!-- split -->g$a<!-- split -->#{p}$tag$', '$tag$a#{p}$tag$'];
        yield 'comment' => ['1 /<!-- split -->* <include refid="outer"/> */', '1 /* #{p} */'];
        yield 'line comment' => ["1 -- skip <!-- split -->#{p}\n", '1 '];
        yield 'spaces' => ["'a <!-- split -->  #{p}'", "'a   #{p}'"];
        yield 'doubled quote' => ["'a'<!-- split -->'#{p}'", "'a''#{p}'"];
        yield 'split opening token' => ['#<!-- split -->{value}', ':value'];
    }

    /** @dataProvider splitSql */
    public function testXmlBoundariesDoNotChangeTheSqlLexer(string $expr, string $expected): void
    {
        $xml = <<<XML
<mapper namespace="Test\Split">
  <sql id="outer"><include refid="inner"/></sql>
  <sql id="inner">#{p}</sql>
  <select id="find" resultType="array">SELECT {$expr}, #{value}</select>
</mapper>
XML;
        $statement = (new MappingCompiler())->compileXml($xml)->mapper->getStatement('find');
        self::assertSame("SELECT {$expected}, :value", $statement->getSql());
        self::assertSame(['value'], $statement->getParamNames());
        self::assertSame([], $statement->getTextParams());
    }

    /** @return iterable<string, array{string}> */
    public static function ambiguousBranches(): iterable
    {
        yield 'quote across if' => ['\'a<if test="flag">#{p}</if>\''];
        yield 'opening quote in branch' => ['<choose><when test="flag">\'</when></choose>#{p}\''];
        yield 'identifier in loop' => ['<foreach collection="ids" item="id">"#{id}</foreach>'];
        yield 'dollar quote across bind' => ['$q$<bind name="n" value="1"/>#{n}$q$'];
        yield 'block comment' => ['/* <if test="flag">#{p}</if> */'];
        yield 'unclosed quote after if' => ['1 <if test="flag"> + 2</if>, \'broken #{p}'];
        yield 'line comment across if' => ['1 -- comment <if test="flag"> + #{p}</if>'];
    }

    /** @dataProvider ambiguousBranches */
    public function testDynamicBranchCannotSplitAQuotedSpan(string $expr): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Unclosed SQL quote or comment');
        (new MapperXmlParser())->parseString('<mapper namespace="Test\Split">'
            . '<select id="find" resultType="array">SELECT ' . $expr . '</select></mapper>');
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
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('in <sql id="bad"> in <select id="find">');
        (new MapperXmlParser())->parseString($xml);
    }

    public function testSqlIncludeIsExpanded(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-include.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $statement = $mapper->getStatement('getUser');
        $this->assertNotNull($statement);

        $normalized = $this->normalizeSql($statement->getSql());
        $this->assertSame(
            'SELECT id, username, uuid FROM users WHERE id = :id',
            $normalized
        );
    }

    public function testSqlIncludeUnknownRefidFails(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/include/include-missing.xml');

        $this->assertFileExists($path);
        $this->expectException(\Archetype\Codegen\Parser\MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testSqlIncludeCycleFails(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/include/include-cycle.xml');

        $this->assertFileExists($path);
        $this->expectException(\Archetype\Codegen\Parser\MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testNestedSqlIncludeIsExpanded(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/include/include-nested.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $statement = $mapper->getStatement('getUser');
        $this->assertNotNull($statement);
        $this->assertSame(
            'SELECT id, username, uuid FROM users WHERE id = :id',
            $statement->getSql()
        );
    }

    public function testSqlWhitespaceIsNormalized(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/sql/sql-formatting.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $statement = $mapper->getStatement('getUser');
        $this->assertNotNull($statement);
        $this->assertSame(
            "SELECT 'a  b' AS val, id FROM users WHERE id = :id",
            $statement->getSql()
        );
    }

    private function normalizeSql(string $sql): string
    {
        return trim(preg_replace('/\\s+/', ' ', $sql) ?? $sql);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
