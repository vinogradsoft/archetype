<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class CodegenResultMapIdStrategyTest extends TestCase
{
    public function testGeneratedIdStrategyIsParsed(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/resultmap/resultmap-idstrategy-generated.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $map = $mapper->getResultMap('UserMap');
        $this->assertNotNull($map);
        $this->assertSame(ResultMapIr::ID_STRATEGY_GENERATED, $map->getIdStrategy());
    }

    public function testGeneratedIdStrategyRequiresSingleId(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/resultmap/resultmap-idstrategy-generated-multi-id.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testGraphInsertMustProvideTheGeneratedKey(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Insert 'save' must provide the generated id");
        (new MappingCompiler())->validateXml(<<<'XML'
<mapper namespace="Test\Generated\MissingKey" interface="Test\Unit\KeylessWriter">
  <resultMap id="UserMap" type="Archetype\Codegen\User\ExampleGeneratedId\User" idStrategy="generated" insert="save">
    <id property="id" column="id"/>
    <result property="email" column="email"/>
  </resultMap>
  <insert id="save">INSERT INTO users (email) VALUES (#{user.email})</insert>
</mapper>
XML);
    }
}

interface KeylessWriter
{
    public function save(\Archetype\Codegen\User\ExampleGeneratedId\User $user): bool;
}
