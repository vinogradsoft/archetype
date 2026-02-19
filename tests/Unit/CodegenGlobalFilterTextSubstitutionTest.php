<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenGlobalFilterTextSubstitutionTest extends TestCase
{
    public function testMapperGlobalFilterRejectsTextSubstitution(): void
    {
        $parser = new MapperXmlParser();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\GlobalFilter" globalFilter="tenant_id = ${tenantId}">
  <select id="find" resultType="array">
    SELECT 1
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('globalFilter does not support text substitution');

        $parser->parseString($xml);
    }

    public function testSelectGlobalFilterRejectsTextSubstitution(): void
    {
        $parser = new MapperXmlParser();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\GlobalFilter2">
  <select id="find" resultType="array" globalFilter="active = ${active}">
    SELECT 1
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('globalFilter does not support text substitution');

        $parser->parseString($xml);
    }
}

