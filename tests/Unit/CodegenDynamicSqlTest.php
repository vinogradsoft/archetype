<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use PHPUnit\Framework\TestCase;

final class CodegenDynamicSqlTest extends TestCase
{
    public function testDynamicSqlIsParsed(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-dynamic.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $findUsers = $mapper->getStatement('findUsers');
        $this->assertNotNull($findUsers);
        $this->assertTrue($findUsers->isDynamic());
        $this->assertContains('username', $findUsers->getTestParams());
        $this->assertContains('uuid', $findUsers->getTestParams());
        $this->assertContains('username', $findUsers->getParamNames());
        $this->assertContains('uuid', $findUsers->getParamNames());

        $findByStatus = $mapper->getStatement('findByStatus');
        $this->assertNotNull($findByStatus);
        $this->assertTrue($findByStatus->isDynamic());
        $this->assertContains('status', $findByStatus->getTestParams());
        $this->assertNotContains('status', $findByStatus->getParamNames());

        $updateUser = $mapper->getStatement('updateUser');
        $this->assertNotNull($updateUser);
        $this->assertTrue($updateUser->isDynamic());
        $this->assertContains('id', $updateUser->getParamNames());
    }

    public function testChooseWithoutWhenIsRejected(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/dynamic/dynamic-choose-missing-when.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testChooseDuplicateOtherwiseIsRejected(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/dynamic/dynamic-choose-duplicate-otherwise.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testInvalidTestExpressionIsRejected(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/dynamic/dynamic-invalid-test-syntax.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testUnknownTestParamIsRejected(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/dynamic/dynamic-unknown-test-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testForeachAndTrimAreParsed(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-foreach.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $statement = $mapper->getStatement('findByIds');
        $this->assertNotNull($statement);
        $this->assertTrue($statement->isDynamic());
        $this->assertContains('ids', $statement->getForeachCollections());
        $this->assertContains('status', $statement->getTestParams());
        $this->assertContains('ids', $statement->getTestParams());
        $this->assertContains('status', $statement->getParamNames());
        $this->assertNotContains('ids', $statement->getParamNames());

        $nodes = $statement->getSqlNodes();
        $this->assertNotNull($nodes);
        $foreach = $this->findForeachNode($nodes);
        $this->assertNotNull($foreach);
        $this->assertSame('null', $foreach->getEmptyMode());
    }

    public function testForeachUnknownCollectionIsRejected(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/dynamic/dynamic-foreach-unknown-collection.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testForeachInvalidItemIsRejected(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/dynamic/dynamic-foreach-invalid-item.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testForeachInvalidTypeIsRejected(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/dynamic/dynamic-foreach-invalid-type.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testForeachKeyValueAliasesAreParsed(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-foreach-map.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $statement = $mapper->getStatement('findByPairs');
        $this->assertNotNull($statement);
        $this->assertTrue($statement->isDynamic());

        $nodes = $statement->getSqlNodes();
        $this->assertNotNull($nodes);
        $foreach = $this->findForeachNode($nodes);
        $this->assertNotNull($foreach);
        $this->assertSame('userId', $foreach->getIndex());
        $this->assertSame('status', $foreach->getItem());
        $this->assertSame('sql', $foreach->getEmptyMode());
        $this->assertSame('1=0', $foreach->getEmptySql()?->getSql());
    }

    public function testForeachEmptyBindIsParsed(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-foreach-empty-binds.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $statement = $mapper->getStatement('findByIdsOrFallback');
        $this->assertNotNull($statement);
        $this->assertTrue($statement->isDynamic());

        $nodes = $statement->getSqlNodes();
        $this->assertNotNull($nodes);
        $foreach = $this->findForeachNode($nodes);
        $this->assertNotNull($foreach);
        $this->assertSame('sql', $foreach->getEmptyMode());
        $this->assertSame('(:fallbackId)', $foreach->getEmptySql()?->getSql());
        $this->assertContains('fallbackId', $foreach->getEmptySql()?->getParams() ?? []);
    }

    public function testForeachSeparatorPlaceholderSyntaxIsRejected(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="Archetype\Codegen\User\DynamicForeachSeparatorPlaceholder">
  <select id="findByIds" resultType="array">
    SELECT * FROM users
    WHERE id IN
    <foreach collection="ids" item="id" open="(" close=")" separator="${sep}">
      #{id}
    </foreach>
  </select>
</mapper>
XML;

        $parser = new MapperXmlParser();

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Placeholder syntax is not supported in <foreach> attribute 'separator'");
        $parser->parseString($xml);
    }

    public function testTrimPrefixPlaceholderSyntaxIsRejected(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="Archetype\Codegen\User\DynamicTrimPrefixPlaceholder">
  <select id="findUsers" resultType="array">
    SELECT * FROM users
    <trim prefix="#{prefix}" prefixOverrides="AND|OR">
      <if test="id != null"> AND id = #{id} </if>
    </trim>
  </select>
</mapper>
XML;

        $parser = new MapperXmlParser();

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Placeholder syntax is not supported in <trim> attribute 'prefix'");
        $parser->parseString($xml);
    }

    public function testForeachEmptyTextPlaceholderIsAllowedByDefault(): void
    {
        $prev = getenv('ARCHETYPE_MAPPER_FOREACH_EMPTY_BIND_ONLY');
        putenv('ARCHETYPE_MAPPER_FOREACH_EMPTY_BIND_ONLY');

        try {
            $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="Archetype\Codegen\User\DynamicForeachEmptyTextDefault" textSubstitution="identifier">
  <select id="findByIdsOrFallback" resultType="array">
    SELECT * FROM users WHERE id IN
    <foreach collection="ids" item="id" open="(" close=")" separator="," empty="${fallbackOrder}">
      #{id}
    </foreach>
  </select>
</mapper>
XML;

            $parser = new MapperXmlParser();
            $mapper = $parser->parseString($xml);

            $statement = $mapper->getStatement('findByIdsOrFallback');
            $this->assertNotNull($statement);
            $nodes = $statement->getSqlNodes();
            $this->assertNotNull($nodes);
            $foreach = $this->findForeachNode($nodes);
            $this->assertNotNull($foreach);
            $this->assertSame('sql', $foreach->getEmptyMode());
            $this->assertSame('${fallbackOrder}', $foreach->getEmptySql()?->getSql());
        } finally {
            if ($prev === false) {
                putenv('ARCHETYPE_MAPPER_FOREACH_EMPTY_BIND_ONLY');
            } else {
                putenv('ARCHETYPE_MAPPER_FOREACH_EMPTY_BIND_ONLY=' . $prev);
            }
        }
    }

    public function testForeachEmptyTextPlaceholderIsRejectedInBindOnlyMode(): void
    {
        $prev = getenv('ARCHETYPE_MAPPER_FOREACH_EMPTY_BIND_ONLY');
        putenv('ARCHETYPE_MAPPER_FOREACH_EMPTY_BIND_ONLY=1');

        try {
            $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="Archetype\Codegen\User\DynamicForeachEmptyTextStrict" textSubstitution="identifier">
  <select id="findByIdsOrFallback" resultType="array">
    SELECT * FROM users WHERE id IN
    <foreach collection="ids" item="id" open="(" close=")" separator="," empty="${fallbackOrder}">
      #{id}
    </foreach>
  </select>
</mapper>
XML;

            $parser = new MapperXmlParser();

            $this->expectException(MapperParseException::class);
            $this->expectExceptionMessage("ARCHETYPE_MAPPER_FOREACH_EMPTY_BIND_ONLY=1");
            $parser->parseString($xml);
        } finally {
            if ($prev === false) {
                putenv('ARCHETYPE_MAPPER_FOREACH_EMPTY_BIND_ONLY');
            } else {
                putenv('ARCHETYPE_MAPPER_FOREACH_EMPTY_BIND_ONLY=' . $prev);
            }
        }
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }

    /**
     * @param array<\Archetype\Codegen\Ir\Sql\SqlNode> $nodes
     */
    private function findForeachNode(array $nodes): ?SqlForeachNode
    {
        foreach ($nodes as $node) {
            if ($node instanceof SqlForeachNode) {
                return $node;
            }
            if ($node instanceof SqlIfNode) {
                $found = $this->findForeachNode($node->getChildren());
                if ($found !== null) {
                    return $found;
                }
                continue;
            }
            if ($node instanceof SqlChooseNode) {
                foreach ($node->getWhens() as $when) {
                    $found = $this->findForeachNode($when->getChildren());
                    if ($found !== null) {
                        return $found;
                    }
                }
                $otherwise = $node->getOtherwise();
                if ($otherwise !== null) {
                    $found = $this->findForeachNode($otherwise);
                    if ($found !== null) {
                        return $found;
                    }
                }
                continue;
            }
            if ($node instanceof SqlWhereNode || $node instanceof SqlSetNode || $node instanceof SqlTrimNode) {
                $found = $this->findForeachNode($node->getChildren());
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }
}
