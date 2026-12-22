<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;

final class CodegenPropertyAndConverterValidationTest extends TestCase
{
    public static function invalidCasts(): iterable
    {
        yield 'unknown scalar' => ['resultMap', 'integer'];
        yield 'nested strict' => ['embeddableMap', 'strict:strict:int'];
        yield 'reserved class' => ['propertyMap', 'class:App\int'];
        yield 'empty method' => ['resultMap', 'enum:App\State::'];
        yield 'invalid method' => ['embeddableMap', 'class:App\State::from-db'];
    }

    /** @dataProvider invalidCasts */
    public function testInvalidCastPointsToTheField(string $map, string $cast): void
    {
        $member = $map === 'propertyMap' ? 'property name="state"' : 'result column="status" property="state"';
        $xml = <<<XML
            <mapper namespace="App\Audit">
              <{$map} id="Record" type="App\Entity\Record">
                <{$member} cast="{$cast}"/>
              </{$map}>
            </mapper>
            XML;
        try {
            (new MappingCompiler())->validateXml($xml);
            self::fail('Invalid cast accepted');
        } catch (MappingException $error) {
            self::assertStringContainsString("Unsupported cast '{$cast}'", $error->getMessage());
            self::assertSame([$map, 'Record', 'state', 3], [
                $error->definitionKind, $error->definitionId, $error->definitionProperty, $error->xmlLine,
            ]);
            self::assertStringContainsString('Record.state', $error->getMessage());
        }
    }

    public function testInvalidResultMapFieldPropertyFailsFast(): void
    {
        $parser = new MappingCompiler();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\Prop">
  <resultMap id="UserMap" type="App\Entity\User">
    <id property="bad-name" column="id"/>
  </resultMap>
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Invalid field property');

        $parser->validateXml($xml);
    }

    public function testInvalidGetterFailsFast(): void
    {
        $parser = new MappingCompiler();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\Getter">
  <resultMap id="UserMap" type="App\Entity\User">
    <result property="id" column="id" readAccess="getter" getter="get-id"/>
  </resultMap>
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Invalid getter');

        $parser->validateXml($xml);
    }

    public function testInvalidPropertyMapMethodFailsFast(): void
    {
        $parser = new MappingCompiler();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\PropertyMap">
  <propertyMap id="Props" type="App\DTO\User">
    <property name="email" access="method" method="get-email"/>
  </propertyMap>
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Invalid property method');

        $parser->validateXml($xml);
    }

    public function testInvalidConverterClassFailsFast(): void
    {
        $parser = new MappingCompiler();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\Converter">
  <resultMap id="UserMap" type="App\Entity\User">
    <result property="id" column="id" converter="Bad/Converter"/>
  </resultMap>
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Invalid converter');

        $parser->validateXml($xml);
    }
}

