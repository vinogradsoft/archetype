<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenSqlPlaceholderValidationTest extends TestCase
{
    /** @dataProvider malformedPlaceholders */
    public function testMalformedPlaceholderIsRejectedDuringParsing(string $placeholder): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('placeholder');
        (new MapperXmlParser())->parseString('<mapper namespace="Test\Broken" textSubstitution="identifier">'
            . '<select id="find" resultType="array">SELECT ' . $placeholder . ' FROM posts</select></mapper>');
    }

    public static function malformedPlaceholders(): iterable
    {
        yield ['#{}'];
        yield ['#{123}'];
        yield ['#{a-b}'];
        yield ['#{id'];
        yield ['${name with spaces}'];
        yield ['${table'];
        yield ['#{outer#{inner}}'];
    }

    /** @dataProvider reservedNames */
    public function testInvalidPhpVariablesCannotReachGeneratedMethods(string $input, string $name): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage($name);
        (new MapperXmlParser())->parseString('<mapper namespace="Test\Broken">'
            . '<select id="find" resultType="array">' . $input . '</select></mapper>');
    }

    public static function reservedNames(): iterable
    {
        yield ['SELECT #{this}', 'this'];
        yield ['SELECT #{_SERVER.id}', '_SERVER'];
        yield ['<bind name="GLOBALS" value="a"/> SELECT #{GLOBALS}', 'GLOBALS'];
        yield ['SELECT id FROM posts <if test="_GET != null">WHERE 1 = 1</if>', '_GET'];
        yield ['SELECT <foreach collection="_POST" item="v">#{v}</foreach>', '_POST'];
    }

    public function testOnlySqlCodeContributesParameters(): void
    {
        $mapper = (new MapperXmlParser())->parseString(<<<'XML'
<mapper namespace="Test\Literals">
  <select id="find" resultType="array">
    SELECT '#{name}' AS a, '${ignored}' AS b, "col#{x}" AS c, $tag$#{a.b.c}$tag$ AS d,
           #{name} AS value /* #{comment} ${comment} */
  </select>
</mapper>
XML);
        $statement = $mapper->getStatement('find');
        self::assertSame(['name'], $statement->getParamNames());
        self::assertSame([], $statement->getTextParams());
        self::assertSame(<<<'SQL'
SELECT '#{name}' AS a, '${ignored}' AS b, "col#{x}" AS c, $tag$#{a.b.c}$tag$ AS d, :name AS value /* #{comment} ${comment} */
SQL, $statement->getSql());
    }

    public function testFilterLiteralsAreNotParametersOrStatementSeparators(): void
    {
        $mapper = (new MapperXmlParser())->parseString(<<<'XML'
<mapper namespace="Test\Filters" globalFilter="tag = ':abc; #{literal} ${literal}' AND id = #{id}">
  <select id="find" resultType="array">SELECT id FROM posts</select>
</mapper>
XML);
        $statement = $mapper->getStatement('find');
        self::assertSame(['id'], $statement->getParamNames());
        self::assertSame(["tag = ':abc; #{literal} \${literal}' AND id = :id"], $statement->getGlobalFilters());
    }

    public function testNestedSqlPlaceholderIsRejectedEvenWithoutInterface(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-sql-placeholder-invalid-nested-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Property path is too deep');

        $parser->parseFile($path);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}

