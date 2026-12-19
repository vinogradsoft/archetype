<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;

final class CodegenPropertyAndConverterValidationTest extends TestCase
{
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

