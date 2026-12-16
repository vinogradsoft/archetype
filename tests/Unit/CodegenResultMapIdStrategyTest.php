<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenResultMapIdStrategyTest extends TestCase
{
    public function testGeneratedIdStrategyIsParsed(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/resultmap/resultmap-idstrategy-generated.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $map = $mapper->getResultMap('UserMap');
        $this->assertNotNull($map);
        $this->assertSame(ResultMapIr::ID_STRATEGY_GENERATED, $map->getIdStrategy());
    }

    public function testGeneratedIdStrategyRequiresSingleId(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/resultmap/resultmap-idstrategy-generated-multi-id.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testGraphInsertMustProvideTheGeneratedKey(): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Insert 'save' must provide the generated id");
        (new MapperXmlParser())->parseString(<<<'XML'
<mapper namespace="Test\Generated\MissingKey" interface="Test\Unit\KeylessWriter">
  <resultMap id="UserMap" type="Archetype\Codegen\User\ExampleGeneratedId\User" idStrategy="generated" insert="save">
    <id property="id" column="id"/>
    <result property="email" column="email"/>
  </resultMap>
  <insert id="save">INSERT INTO users (email) VALUES (#{user.email})</insert>
</mapper>
XML);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}

interface KeylessWriter
{
    public function save(\Archetype\Codegen\User\ExampleGeneratedId\User $user): bool;
}
