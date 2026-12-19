<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;

final class CodegenXmlDoctypeTest extends TestCase
{
    public function testParserRejectsDoctype(): void
    {
        $parser = new MappingCompiler();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE mapper [
  <!ENTITY xxe SYSTEM "file:///etc/passwd">
]>
<mapper namespace="App\Audit\Doctype">
  <select id="noop">SELECT 1</select>
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('DOCTYPE is not allowed');

        $parser->validateXml($xml);
    }
}

