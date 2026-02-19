<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenXmlDoctypeTest extends TestCase
{
    public function testParserRejectsDoctype(): void
    {
        $parser = new MapperXmlParser();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE mapper [
  <!ENTITY xxe SYSTEM "file:///etc/passwd">
]>
<mapper namespace="App\Audit\Doctype">
  <select id="noop">SELECT 1</select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('DOCTYPE is not allowed');

        $parser->parseString($xml);
    }
}

