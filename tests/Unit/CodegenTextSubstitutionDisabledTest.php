<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenTextSubstitutionDisabledTest extends TestCase
{
    public function testTextSubstitutionIsDisabledByDefault(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="Archetype\Codegen\User\ExampleTextSubDisabled">
  <select id="selectUsers" resultType="array">
    SELECT * FROM users ORDER BY ${orderBy}
  </select>
</mapper>
XML;

        $parser = new MapperXmlParser();

        $this->expectException(MapperParseException::class);
        $parser->parseString($xml);
    }
}
